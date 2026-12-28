<?php
declare(strict_types=1);
// Server-side OAuth and YouTube integration. The agent never receives OAuth or stream keys.
const YT_SCOPE='https://www.googleapis.com/auth/youtube.force-ssl';
const YT_HORIZON=14*86400;
const YT_BIND_AHEAD=3600;
const YT_LABELS=['queued'=>'In coda','working'=>'Operazione in corso','staged'=>'Creata · attesa associazione','ready'=>'Pronta su YouTube','error'=>'Errore — verifica','uncertain'=>'Creazione da verificare','deleted'=>'Annullata su YouTube'];
function ensureYoutubeSchema(): void {
    global $db;
    ensureScheduleSchema();
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_yt_settings','sc_yt_channels','sc_yt_templates','sc_yt_jobs')")->fetchColumn();
    if($n!==4)foreach(explode(';',(string)file_get_contents(__DIR__.'/youtube_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
    // Existing models/events remain "not specified" (NULL). New jobs copy
    // the chosen preference; the upgrade never changes an armed broadcast.
    $count=static fn()=>(int)q("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND ((table_name='sc_yt_templates' AND column_name='chat_enabled') OR (table_name='sc_yt_jobs' AND column_name IN ('chat_enabled','chat_confirmed_at')))")->fetchColumn();
    if($count()===3)return;
    global $cfg;
    $lock='sc_yt_chat_schema_'.substr(hash('sha256',$cfg['db_name']),0,32);
    if(!(int)q('SELECT GET_LOCK(?,5)',[$lock])->fetchColumn())throw new DomainException('Aggiornamento schema YouTube in corso. Riprova.');
    try{
        foreach([['sc_yt_templates','chat_enabled','TINYINT NULL DEFAULT NULL'],['sc_yt_jobs','chat_enabled','TINYINT NULL DEFAULT NULL'],['sc_yt_jobs','chat_confirmed_at','DATETIME NULL']] as [$table,$column,$definition]){
            if(!(int)q('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?',[$table,$column])->fetchColumn())
                $db->exec("ALTER TABLE $table ADD COLUMN $column $definition");
        }
    }finally{q('SELECT RELEASE_LOCK(?)',[$lock]);}
}
function ytLockName(): string {global $cfg;return 'sc_yt_'.substr(hash('sha256',$cfg['db_name']),0,40);}
function ytLock(): void {if(!(int)q('SELECT GET_LOCK(?,2)',[ytLockName()])->fetchColumn())throw new DomainException('Sincronizzazione YouTube in corso. Riprova tra poco.');}
function ytUnlock(): void {q('SELECT RELEASE_LOCK(?)',[ytLockName()]);}
function ytKey(): string {global $key;return hash_hmac('sha256','sc-youtube-v1',$key,true);}
function ytSeal(string $v): string {return seal($v,ytKey());}
function ytUnseal(string $v): string {return unseal($v,ytKey());}
function ytId($v,int $max=128): bool {return is_string($v)&&strlen($v)<= $max&&preg_match('/^[A-Za-z0-9_-]+$/D',$v)===1;}
function ytText(string $v,int $max,string $label,bool $empty=false): string {
    $v=trim($v);
    if((!$empty&&$v==='')||strlen($v)>$max||!preg_match('//u',$v)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$v))throw new DomainException($label.' non valido (max '.$max.' byte).');
    return $v;
}
function ytRedirectUri(): string {global $cfg;return rtrim($cfg['base_url'],'/').'/youtube_callback.php';}
function ytSettings(): ?array {return q('SELECT * FROM sc_yt_settings WHERE id=1')->fetch()?:null;}
function ytOAuthUrl(array $s,string $state,string $verifier): string {
    return 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
        'client_id'=>$s['client_id'],'redirect_uri'=>ytRedirectUri(),'response_type'=>'code','scope'=>YT_SCOPE,
        'access_type'=>'offline','prompt'=>'consent select_account','state'=>$state,
        'code_challenge'=>rtrim(strtr(base64_encode(hash('sha256',$verifier,true)),'+/','-_'),'='),'code_challenge_method'=>'S256'
    ],'', '&',PHP_QUERY_RFC3986);
}
final class YtHttpError extends RuntimeException {
    public function __construct(public readonly int $httpStatus,public readonly string $reason){parent::__construct('Google HTTP '.$httpStatus.' ('.$reason.').');}
}
function ytHttp(string $url,string $method,array $headers=[],?string $body=null): array {
    // Test transport is only enabled by the standalone CLI fixture (not deployed).
    if(PHP_SAPI==='cli'&&defined('SC_YOUTUBE_TEST')&&SC_YOUTUBE_TEST===true)return ($GLOBALS['scYoutubeTestTransport'])($url,$method,$headers,$body);
    if(!extension_loaded('curl'))throw new DomainException('Abilita PHP cURL sul server.');
    $ch=curl_init($url);$response='';
    curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>12,
        CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION=>static function($ch,string $data)use(&$response):int{if(strlen($response)+strlen($data)>3*1024*1024)return 0;$response.=$data;return strlen($data);}]);
    if($body!==null)curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
    $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
    if($ok===false)throw new YtHttpError(0,'transport');
    $decoded=$response!==''?json_decode($response,true):[];
    if($status<200||$status>=300){
        $reason=is_array($decoded)?($decoded['error']['errors'][0]['reason']??$decoded['error']['status']??(is_string($decoded['error']??null)?$decoded['error']:'api_error')):'api_error';
        throw new YtHttpError($status,is_string($reason)&&preg_match('/^[A-Za-z0-9_]{1,60}$/D',$reason)?$reason:'api_error');
    }
    if(!is_array($decoded))throw new YtHttpError(0,'invalid_response');
    return $decoded;
}
function ytToken(array $args,array $s): array {
    return ytHttp('https://oauth2.googleapis.com/token','POST',['Content-Type: application/x-www-form-urlencoded'],
        http_build_query($args+['client_id'=>$s['client_id'],'client_secret'=>ytUnseal($s['client_secret'])],'','&',PHP_QUERY_RFC3986));
}
function ytAccess(string $channel): string {
    $s=ytSettings();$c=q('SELECT refresh_secret FROM sc_yt_channels WHERE id=?',[$channel])->fetch();
    if(!$s||!$c)throw new DomainException('Canale non collegato.');
    $token=ytToken(['grant_type'=>'refresh_token','refresh_token'=>ytUnseal($c['refresh_secret'])],$s);
    $access=$token['access_token']??null;
    if(!is_string($access)||$access===''||preg_match('/[\r\n]/',$access))throw new DomainException('Token Google mancante.');
    if(is_string($token['refresh_token']??null)&&$token['refresh_token']!=='')
        q('UPDATE sc_yt_channels SET refresh_secret=? WHERE id=?',[ytSeal($token['refresh_token']),$channel]);
    return $access;
}
function ytApi(string $token,string $resource,array $params=[],string $method='GET',?array $body=null): array {
    // All callers use fixed resource names. No user-controlled destinations.
    if(!in_array($resource,['channels','liveStreams','liveBroadcasts','liveBroadcasts/bind','playlists','playlistItems','videos'],true))throw new LogicException('Resource');
    return ytHttp('https://www.googleapis.com/youtube/v3/'.$resource.'?'.http_build_query($params,'','&',PHP_QUERY_RFC3986),$method,
        ['Authorization: Bearer '.$token,'Content-Type: application/json'], $body===null?null:json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
}
function ytList(string $token,string $resource,array $params,int $pages=5,bool $complete=false): array {
    $items=[];$next=null;
    for($i=0;$i<$pages;$i++){
        $r=ytApi($token,$resource,$params+($next?['pageToken'=>$next]:[]));
        if(!is_array($r['items']??null))throw new YtHttpError(0,'invalid_list');
        array_push($items,...$r['items']);$next=$r['nextPageToken']??null;if(!$next)break;
    }
    if($complete&&$next)throw new DomainException('Troppe dirette per verificare in sicurezza la chiave.');
    return $items;
}
function ytInventory(string $channel): array {
    $token=ytAccess($channel);$out=['streams'=>[],'playlists'=>[]];
    // Do not request cdn.ingestionInfo (contains the actual stream key).
    foreach(ytList($token,'liveStreams',['part'=>'snippet,status,contentDetails','mine'=>'true','maxResults'=>50]) as $r){
        if(!ytId($r['id']??null)||($r['contentDetails']['isReusable']??false)!==true)continue;
        $out['streams'][]=['id'=>$r['id'],'title'=>(string)($r['snippet']['title']??$r['id']),'state'=>(string)($r['status']['streamStatus']??''),'health'=>(string)($r['status']['healthStatus']['status']??'')];
    }
    foreach(ytList($token,'playlists',['part'=>'snippet','mine'=>'true','maxResults'=>50]) as $r)
        if(ytId($r['id']??null))$out['playlists'][]=['id'=>$r['id'],'title'=>(string)($r['snippet']['title']??$r['id'])];
    q('UPDATE sc_yt_channels SET inventory=?,synced_at=UTC_TIMESTAMP() WHERE id=?',[json_encode($out,JSON_THROW_ON_ERROR),$channel]);
    return $out;
}
function ytInventoryStored(array $c): array {return json_decode((string)($c['inventory']??''),true)?:['streams'=>[],'playlists'=>[]];}
function ytTemplate(string $id): ?array {return scheduleId($id)?(q('SELECT * FROM sc_yt_templates WHERE id=?',[$id])->fetch()?:null):null;}
function ytTemplateOptions(string $agent): array {return q('SELECT t.id,t.label,t.default_title,t.profile_name,t.chat_enabled,c.title AS channel_title FROM sc_yt_templates t JOIN sc_yt_channels c ON c.id=t.channel_id WHERE t.agent_id=? AND t.archived=0 ORDER BY t.label',[$agent])->fetchAll();}
function ytThumb(array $f): array {
    if(($f['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return [null,null];
    if(($f['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file((string)($f['tmp_name']??''))||($f['size']??0)>2*1024*1024)throw new DomainException('Miniatura: JPG/PNG, massimo 2 MiB.');
    $data=file_get_contents($f['tmp_name']);$info=$data!==false?@getimagesizefromstring($data):false;
    if(!$info||!in_array($info['mime'],['image/jpeg','image/png'],true)||$info[0]<1||$info[1]<1||$info[0]*$info[1]>20000000)throw new DomainException('Miniatura non valida.');
    return [$info['mime'],$data];
}
function ytBroadcastBody(array $event,array $t): array {
    return ['snippet'=>['title'=>ytText($event['title'],100,'Titolo YouTube'),'description'=>$t['description'],
        'scheduledStartTime'=>gmdate('Y-m-d\TH:i:s\Z',(int)$event['start_at']),'scheduledEndTime'=>gmdate('Y-m-d\TH:i:s\Z',(int)$event['end_at'])],
        'status'=>['privacyStatus'=>$t['privacy'],'selfDeclaredMadeForKids'=>(bool)$t['made_for_kids']],
        'contentDetails'=>['enableAutoStart'=>true,'enableAutoStop'=>true,'enableDvr'=>(bool)$t['dvr'],'monitorStream'=>['enableMonitorStream'=>false]]];
}
// This is an operator preference, NOT a writable Google API property.
function ytChatChoice($value): int {
    if(!in_array($value,['0','1',0,1],true))throw new DomainException('Preferenza chat non valida.');
    return (int)$value;
}
function ytChatDefault(array $template): int {return ytChatChoice($template['chat_enabled']??0);}
function ytChatValidate(int $choice,array $template): void {
    if($choice===1&&!empty($template['made_for_kids']))throw new DomainException('YouTube disattiva la chat per i contenuti destinati ai bambini. Seleziona Chat: No.');
}
function ytChatLabel($choice): string {return $choice===null?'Non impostata':((int)$choice===0?'No':'Sì');}
function ytChatWarning(array $job): bool {return ($job['chat_enabled']??null)!==null&&(int)$job['chat_enabled']===0&&empty($job['chat_confirmed_at']);}
function ytCreateJob(string $id,array $template): void {
    q('INSERT INTO sc_yt_jobs(event_id,template_id,chat_enabled,updated_at) VALUES(?,?,?,UTC_TIMESTAMP())',[$id,$template['id'],ytChatDefault($template)]);
}
function ytJob(string $id): ?array {return q('SELECT * FROM sc_yt_jobs WHERE event_id=?',[$id])->fetch()?:null;}
function ytCheckSlot(array $t,array $times,string $except=''): void {
    $rows=q('SELECT e.id,e.title,e.prepare_at,e.close_at FROM sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id JOIN sc_schedule_events e ON e.id=j.event_id WHERE t.channel_id=? AND t.stream_id=? AND e.canceled=0 AND e.id<>? AND e.prepare_at<? AND e.close_at>?',[$t['channel_id'],$t['stream_id'],$except,$times['close_at']+60,$times['prepare_at']-60])->fetchAll();
    foreach($rows as $r)if(scheduleOverlap($times,$r))throw new DomainException('Chiave YouTube già riservata: '.$r['title'].'.');
}
function ytQueueEdit(string $id): void {
    $j=ytJob($id);if(!$j)return;
    if(in_array($j['status'],['working','uncertain'],true))throw new DomainException('Risolvi prima la sincronizzazione YouTube di questo evento.');
    q("UPDATE sc_yt_jobs SET operation=IF(broadcast_id IS NULL,'create','update'),status='queued',message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
}
function ytQueueCancel(string $id): void {
    $j=ytJob($id);if(!$j)return;
    if($j['status']==='working')throw new DomainException('Risolvi prima l’operazione YouTube in corso.');
    if($j['status']==='uncertain')return; // Local cancellation must remain possible. Reconciliation will delete or close the job.
    q("UPDATE sc_yt_jobs SET operation='delete',status=IF(broadcast_id IS NULL,'deleted','queued'),message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
}
function ytReady(string $id,string $agent,string $state): void {
    global $db;
    $db->beginTransaction();
    try{
        if(!q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL FOR UPDATE',[$agent])->fetchColumn())throw new DomainException('Regia revocata.');
        q("UPDATE sc_yt_jobs SET status='ready',remote_status=?,remote_checked_at=UTC_TIMESTAMP(),message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$state,$id]);
        scheduleBump($agent);audit('system:youtube','youtube.ready',$id);$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function ytRemote(string $token,string $id): ?array {
    if(!ytId($id,64))throw new DomainException('ID video non valido.');
    $r=ytApi($token,'liveBroadcasts',['part'=>'id,snippet,status,contentDetails','id'=>$id]);
    if(!is_array($r['items']??null))throw new YtHttpError(0,'invalid_list');
    return $r['items'][0]??null;
}
function ytLifecycle(?array $r): string {return (string)($r['status']['lifeCycleStatus']??'missing');}
function ytMessage(Throwable $e): string {return $e instanceof DomainException||$e instanceof YtHttpError?substr($e->getMessage(),0,240):'Errore interno. Verificare il log PHP.';}
function ytBindingAvailable(string $token,string $video,array $t): bool {
    // Refuse to arm a reused key while any other pending/active broadcast is bound.
    // Includes unmanaged broadcasts made in Studio; no auto-deletion or unbinding.
    foreach(['active','upcoming'] as $kind)
        foreach(ytList($token,'liveBroadcasts',['part'=>'id,contentDetails,status','broadcastStatus'=>$kind,'broadcastType'=>'all','maxResults'=>50],5,true) as $r)
            if(($r['id']??null)!==$video&&($r['contentDetails']['boundStreamId']??null)===$t['stream_id'])return false;
    $stream=ytApi($token,'liveStreams',['part'=>'status,contentDetails','id'=>$t['stream_id']]);
    $st=$stream['items'][0]??null;
    return is_array($st)&&($st['contentDetails']['isReusable']??false)===true&&in_array($st['status']['streamStatus']??null,['ready','inactive','created'],true);
}
function ytProcessOne(?string $onlyEvent=null): string {
    // The global advisory lock serializes worker and all editorial writes. No transaction across HTTP.
    // One-shots are publishable immediately, including far-future ones; a series uses the rolling horizon.
    $now=time();$args=[$now+YT_HORIZON,$now+YT_BIND_AHEAD];
    $where="(j.status='working' OR (j.status='queued' AND (j.operation IN ('delete','update') OR e.series_id IS NULL OR e.prepare_at<=?)) OR (j.status='staged' AND e.prepare_at<=? AND j.updated_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 SECOND)))";
    if($onlyEvent!==null){
        if(!scheduleId($onlyEvent))throw new DomainException('Evento non valido.');
        // Explicit create-link action may not arm another event or run unrelated maintenance.
        $where.=" AND e.id=? AND e.series_id IS NULL AND e.canceled=0 AND j.operation IN ('create','update') AND j.status IN ('queued','working')";
        $args[]=$onlyEvent;
    }
    $args[]=$now+YT_BIND_AHEAD;
    $j=q("SELECT j.*,e.agent_id,e.title,e.start_at,e.end_at,e.prepare_at,e.canceled,a.revoked_at FROM sc_yt_jobs j JOIN sc_schedule_events e ON e.id=j.event_id JOIN sc_agents a ON a.id=e.agent_id WHERE ".$where." ORDER BY (j.status='working') DESC,(j.operation='delete') DESC,(j.status='staged') DESC,(e.prepare_at<=?) DESC,(e.series_id IS NULL) DESC,e.prepare_at LIMIT 1",$args)->fetch();
    if(!$j)return $onlyEvent!==null?'Link già creato o evento non idoneo. Ricarica il palinsesto.':(ytReplayOne()??ytMonitorOne()??'Nessuna operazione in coda.');

    $id=$j['event_id'];$video=$j['broadcast_id'];$op=$j['operation'];$t=ytTemplate($j['template_id']);
    if($j['status']==='working'&&!$video&&$op==='create'){
        q("UPDATE sc_yt_jobs SET status='uncertain',message='Verificare in YouTube Studio prima di ripetere la creazione.',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);return 'Creazione interrotta: verifica manuale richiesta.';
    }
    $inserting=false;
    try{
        if(!$t)throw new DomainException('Modello non trovato.');
        if($op!=='delete'&&($j['canceled']||$j['revoked_at']!==null||(int)$j['prepare_at']<=time()+300))throw new DomainException('Evento annullato, revocato o troppo vicino. Nessun nuovo avvio.');
        $token=ytAccess($t['channel_id']);
        q("UPDATE sc_yt_jobs SET status='working',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
        if($op==='delete'){
            if($video){
                $r=ytRemote($token,$video);$life=ytLifecycle($r);
                if($r&&(!in_array($life,['created','ready'],true)||($r['snippet']['channelId']??'')!==$t['channel_id']))throw new DomainException('Diretta non più programmata: non verrà eliminata.');
                if($r)ytApi($token,'liveBroadcasts',['id'=>$video],'DELETE');
            }
            q("UPDATE sc_yt_jobs SET status='deleted',message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
            audit('system:youtube','youtube.deleted',$id);return 'Diretta annullata su YouTube.';
        }
        $body=ytBroadcastBody($j,$t);
        if(!$video){
            $inserting=true;
            $r=ytApi($token,'liveBroadcasts',['part'=>'snippet,status,contentDetails'],'POST',$body);
            $video=$r['id']??null;
            if(!ytId($video,64))throw new YtHttpError(0,'missing_id');
            q('UPDATE sc_yt_jobs SET broadcast_id=?,chat_confirmed_at=NULL WHERE event_id=?',[$video,$id]);$inserting=false;
        }else{
            $r=ytRemote($token,$video);
            if(!$r||!in_array(ytLifecycle($r),['created','ready'],true)||($r['snippet']['channelId']??'')!==$t['channel_id'])throw new DomainException('Broadcast non modificabile: controlla YouTube Studio.');
            // Only edit schedule/title for an existing broadcast. Preserve other remote settings.
            if($op==='update')ytApi($token,'liveBroadcasts',['part'=>'snippet'],'PUT',['id'=>$video,'snippet'=>$body['snippet']]);
        }
        if($op!=='bind'){
        if($t['thumbnail']!==null){
            ytHttp('https://www.googleapis.com/upload/youtube/v3/thumbnails/set?'.http_build_query(['videoId'=>$video,'uploadType'=>'media']),'POST',
               ['Authorization: Bearer '.$token,'Content-Type: '.$t['thumb_mime']],$t['thumbnail']);
        }
        if($t['playlist_id']){
            $p=ytApi($token,'playlistItems',['part'=>'id','playlistId'=>$t['playlist_id'],'videoId'=>$video,'maxResults'=>1]);
            if(!is_array($p['items']??null))throw new YtHttpError(0,'invalid_playlist');
            if(!$p['items'])ytApi($token,'playlistItems',['part'=>'snippet'],'POST',['snippet'=>['playlistId'=>$t['playlist_id'],'resourceId'=>['kind'=>'youtube#video','videoId'=>$video]]]);
        }
        // Metadata has been uploaded. Persist the next phase before arming.
        q("UPDATE sc_yt_jobs SET operation='bind',status='staged',message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
        }
        if((int)$j['prepare_at']>time()+YT_BIND_AHEAD){
            // An edit to a previously armed event may move it much later.
            // Remove its binding only if the remote broadcast is safely future.
            $r=ytRemote($token,$video);
            if(($r['contentDetails']['boundStreamId']??null)===$t['stream_id']){
                if(!in_array(ytLifecycle($r),['created','ready'],true))throw new DomainException('Diretta già in uso: non scollegata.');
                ytApi($token,'liveBroadcasts/bind',['part'=>'id,contentDetails','id'=>$video],'POST');
            }
            return 'Diretta creata. Link disponibile; chiave da associare prima della preparazione.';
        }
        if(!ytBindingAvailable($token,$video,$t)){
            q("UPDATE sc_yt_jobs SET operation='bind',status='staged',message='Chiave occupata o altro broadcast ancora associato. Nuovo controllo automatico.',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
            return 'Chiave non libera: nessun avvio autorizzato.';
        }
        q("UPDATE sc_yt_jobs SET operation='bind',status='working',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);
        $r=ytApi($token,'liveBroadcasts/bind',['part'=>'id,contentDetails,status','id'=>$video,'streamId'=>$t['stream_id']],'POST');
        if(($r['contentDetails']['boundStreamId']??null)!==$t['stream_id'])throw new DomainException('Associazione stream non confermata.');
        $r=ytRemote($token,$video);$life=ytLifecycle($r);
        if($life!=='ready'||($r['contentDetails']['boundStreamId']??null)!==$t['stream_id']||($r['contentDetails']['enableAutoStart']??false)!==true||($r['contentDetails']['enableAutoStop']??false)!==true)
            throw new DomainException('Diretta non pronta o auto start/stop non verificati.');
        if((int)$j['prepare_at']<=time()+300)throw new DomainException('Preparazione troppo vicina: verifica in regia.');
        ytReady($id,$j['agent_id'],$life);
        return 'Diretta predisposta e inviata al palinsesto.';
    }catch(Throwable $e){
        // Ambiguous POST / insert: never automatically create a second broadcast.
        $uncertain=$inserting&&(!($e instanceof YtHttpError)||$e->httpStatus===0||$e->httpStatus>=500||in_array($e->httpStatus,[408,409,429],true));
        q('UPDATE sc_yt_jobs SET status=?,message=?,updated_at=UTC_TIMESTAMP() WHERE event_id=?',[$uncertain?'uncertain':'error',ytMessage($e),$id]);
        audit('system:youtube','youtube.'.($uncertain?'uncertain':'error'),$id);return ytMessage($e);
    }
}
function ytPoll(string $channel): array {
    $token=ytAccess($channel);
    $out=[];
    foreach(['active','upcoming'] as $filter)
        foreach(ytList($token,'liveBroadcasts',['part'=>'id,snippet,status,contentDetails','broadcastStatus'=>$filter,'broadcastType'=>'all','maxResults'=>50],2) as $r)
            if(ytId($r['id']??null,64)){
                $out[$r['id']]=['id'=>$r['id'],'title'=>(string)($r['snippet']['title']??''),'state'=>ytLifecycle($r),'start'=>(string)($r['snippet']['scheduledStartTime']??'')];
                q('UPDATE sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id SET j.remote_status=?,j.remote_checked_at=UTC_TIMESTAMP() WHERE j.broadcast_id=? AND t.channel_id=?',[ytLifecycle($r),$r['id'],$channel]);
            }
    return array_values($out);
}
function ytMonitorOne(): ?string {
    // Limit automatic monitoring to recent/near-term broadcasts and keep encoder authorization
    // separate from remote lifecycle observations (owned stops must not disappear).
    $j=q("SELECT j.event_id,j.broadcast_id,t.channel_id FROM sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id JOIN sc_schedule_events e ON e.id=j.event_id WHERE j.status='ready' AND j.broadcast_id IS NOT NULL AND COALESCE(j.remote_status,'') NOT IN ('complete','revoked') AND e.prepare_at<? AND e.end_at>? AND (j.remote_checked_at IS NULL OR j.remote_checked_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE)) ORDER BY j.remote_checked_at LIMIT 1",[time()+3600,time()-86400])->fetch();
    if(!$j)return null;
    try{
        $r=ytRemote(ytAccess($j['channel_id']),$j['broadcast_id']);$life=ytLifecycle($r);
        q('UPDATE sc_yt_jobs SET remote_status=?,remote_checked_at=UTC_TIMESTAMP() WHERE event_id=?',[$life,$j['event_id']]);
        return 'Stato YouTube aggiornato: '.$life;
    }catch(Throwable $e){q('UPDATE sc_yt_jobs SET remote_checked_at=UTC_TIMESTAMP() WHERE event_id=?',[$j['event_id']]);return ytMessage($e);}
}
function ytReplayOne(): ?string {
    // Only completed managed broadcasts, optional privacy change. One per worker invocation.
    $j=q("SELECT j.event_id,j.broadcast_id,t.channel_id FROM sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id JOIN sc_schedule_events e ON e.id=j.event_id WHERE j.status='ready' AND j.broadcast_id IS NOT NULL AND t.replay_unlisted=1 AND j.replay_done=0 AND e.canceled=0 AND e.end_at<? AND e.end_at>? AND j.updated_at<=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 5 MINUTE) ORDER BY j.updated_at LIMIT 1",[time()-300,time()-7*86400])->fetch();
    if(!$j)return null;
    try{
        $token=ytAccess($j['channel_id']);$r=ytRemote($token,$j['broadcast_id']);$life=ytLifecycle($r);
        q('UPDATE sc_yt_jobs SET remote_status=?,remote_checked_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE event_id=?',[$life,$j['event_id']]);
        if($life!=='complete'||($r['snippet']['channelId']??'')!==$j['channel_id'])return null;
        $v=ytApi($token,'videos',['part'=>'status','id'=>$j['broadcast_id']]);$status=$v['items'][0]['status']??null;
        if(!is_array($status))throw new DomainException('Stato replay non disponibile.');
        // Preserve other writable fields, avoiding read-only response properties.
        $new=array_intersect_key($status,array_flip(['embeddable','license','publicStatsViewable','selfDeclaredMadeForKids']));
        $new['privacyStatus']='unlisted';
        ytApi($token,'videos',['part'=>'status'],'PUT',['id'=>$j['broadcast_id'],'status'=>$new]);
        q('UPDATE sc_yt_jobs SET replay_done=1,message=\'\',updated_at=UTC_TIMESTAMP() WHERE event_id=?',[$j['event_id']]);
        audit('system:youtube','youtube.replay_unlisted',$j['event_id']);return 'Replay impostato come non in elenco.';
    }catch(Throwable $e){q('UPDATE sc_yt_jobs SET message=?,updated_at=UTC_TIMESTAMP() WHERE event_id=?',[ytMessage($e),$j['event_id']]);return ytMessage($e);}
}
function ytRun(?string $onlyEvent=null): string {
    ytLock();
    try{q('UPDATE sc_yt_settings SET last_run=UTC_TIMESTAMP() WHERE id=1');$m=ytProcessOne($onlyEvent);return $m;}
    finally{ytUnlock();}
}
