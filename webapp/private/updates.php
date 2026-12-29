<?php
declare(strict_types=1);
const UPDATE_REPO='iz2zoz/StreamControl';
const UPDATE_MODES=['off'=>'Disattivati','notify'=>'Solo notifica','manual'=>'Su comando','auto'=>'Automatici'];
const UPDATE_REASONS=['policy'=>'Solo consultazione / disattivato','installation'=>'Installazione Inno non verificata o chiave assente','window'=>'Fuori finestra','busy'=>'Agent occupato','schedule'=>'Palinsesto non sicuro','obs'=>'OBS non chiuso o non verificato','ready'=>'Pronto'];
const UPDATE_STATES=['queued'=>'In attesa','installing'=>'Installazione in corso','success'=>'Verificato','failed'=>'Non applicato','rolled_back'=>'Ripristinato','expired'=>'Scaduto','canceled'=>'Annullato','unknown'=>'Esito non ricevuto'];
const UPDATE_CODES=['verified','helper','unsafe','parent_busy','backup','installer','probe','rollback','manual_recovery','changed','timeout'];
const UPDATE_CODE_LABELS=['verified'=>'Nuova versione verificata','helper'=>'Avvio updater non riuscito','unsafe'=>'Condizioni di sicurezza cambiate','parent_busy'=>'Agent precedente ancora in esecuzione','backup'=>'Backup non riuscito','installer'=>'Installazione non riuscita','probe'=>'Verifica di avvio non riuscita','rollback'=>'Ripristino dei binari','manual_recovery'=>'Intervento manuale necessario','changed'=>'Versione o autorizzazione cambiata','timeout'=>'Tempo scaduto / esito non ricevuto'];
const UPDATE_SERVER_REASONS=['ready'=>'Condizioni centrali soddisfatte','obs_missing'=>'Stato OBS non ricevuto','obs_open'=>'OBS non risulta chiuso','obs_stale'=>'Stato OBS non recente','obs_pending'=>'Comando OBS in attesa','event_near'=>'Evento in corso o preparazione entro 30 minuti','override'=>'Override attivo','override_pending'=>'Comando override in attesa','schedule_missing'=>'Palinsesto non ancora sincronizzato','schedule_revision'=>'Revisione del palinsesto non confermata','schedule_stale'=>'Sincronizzazione del palinsesto non recente'];
const UPDATE_ELIGIBILITY_LABELS=['unreported'=>'Nessun contatto aggiornamenti','stale'=>'Contatto non recente','no_release'=>'Nessuna release verificata','current'=>'Versione aggiornata','ahead'=>'Versione locale più recente','key_missing'=>'Chiave pubblica assente','key_mismatch'=>'Chiave diversa dal catalogo','policy'=>'Installazione remota non consentita','eligible'=>'Aggiornamento disponibile'];
function ensureUpdateSchema(): void {
    global $db;
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_update_catalog','sc_update_agents','sc_update_jobs')")->fetchColumn();
    if($n!==3)foreach(explode(';',(string)file_get_contents(__DIR__.'/update_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
    q('INSERT IGNORE INTO sc_update_catalog(id) VALUES(1)');
}
function updVersion($v): bool {return is_string($v)&&preg_match('/^(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})\.(0|[1-9][0-9]{0,3})$/D',$v)===1;}
function updHex($v,int $length): bool {return is_string($v)&&strlen($v)===$length&&preg_match('/^[0-9a-f]+$/D',$v)===1;}
function updNewer(string $v,string $current): bool {return updVersion($v)&&updVersion($current)&&version_compare($v,$current,'>');}
function updKey(string $pem): array {
    $pem=trim($pem);
    if(strlen($pem)>2048||!str_starts_with($pem,'-----BEGIN PUBLIC KEY-----')||!str_ends_with($pem,'-----END PUBLIC KEY-----')||str_contains($pem,'PRIVATE KEY'))
        throw new DomainException('Chiave pubblica PEM non valida.');
    $key=openssl_pkey_get_public($pem);
    if(!$key)throw new DomainException('Chiave pubblica PEM non valida.');
    $d=openssl_pkey_get_details($key);
    if(!$d||$d['type']!==OPENSSL_KEYTYPE_RSA||$d['bits']<3072||$d['bits']>4096)throw new DomainException('Serve una chiave RSA 3072/4096.');
    $der=base64_decode(preg_replace('/\s+|-----BEGIN PUBLIC KEY-----|-----END PUBLIC KEY-----/','',$d['key']),true);
    if($der===false)throw new DomainException('Chiave pubblica non valida.');
    return ['pem'=>$d['key'],'fingerprint'=>hash('sha256',$der),'key'=>$key];
}
function updManifest($envelope,string $pem): array {
    if(!is_array($envelope)||!is_string($envelope['payload']??null)||!is_string($envelope['signature']??null)||strlen($envelope['payload'])>8192||strlen($envelope['signature'])>1024)
        throw new DomainException('Manifest non valido.');
    $raw=base64_decode($envelope['payload'],true);$sig=base64_decode($envelope['signature'],true);
    $key=updKey($pem);
    if($raw===false||$sig===false||openssl_verify($raw,$sig,$key['key'],OPENSSL_ALGO_SHA256)!==1)throw new DomainException('Firma release non valida.');
    $m=json_decode($raw,true,8);
    if(!is_array($m)||($m['schema']??null)!==1||($m['repository']??null)!==UPDATE_REPO||!updVersion($m['version']??null)||!updHex($m['sha256']??null,64)||
        !is_int($m['size']??null)||$m['size']<100000||$m['size']>300*1024*1024)
        throw new DomainException('Manifest release non valido.');
    $v=$m['version'];$url='https://github.com/'.UPDATE_REPO.'/releases/download/v'.$v.'/StreamControl-Agent-'.$v.'-win-x64-setup.exe';
    if(($m['url']??null)!==$url)throw new DomainException('Canale release non autorizzato.');
    return ['version'=>$v,'hash'=>hash('sha256',$raw),'envelope'=>['payload'=>$envelope['payload'],'signature'=>$envelope['signature']]];
}
function updCatalog(): array {return q('SELECT * FROM sc_update_catalog WHERE id=1')->fetch();}
function updCurrent(array $c): ?array {
    if(!$c['public_key']||!$c['envelope'])return null;
    try{$m=updManifest(json_decode($c['envelope'],true,8),$c['public_key']);return $m['hash']===$c['manifest_hash']&&$m['version']===$c['version']?$m:null;}
    catch(Throwable){return null;}
}
function updTrustedUrl(string $url): bool {
    $p=parse_url($url);
    return $p!==false&&($p['scheme']??null)==='https'&&!isset($p['user'])&&!isset($p['pass'])&&(!isset($p['port'])||$p['port']===443)&&
        in_array(strtolower($p['host']??''),['github.com','release-assets.githubusercontent.com','objects.githubusercontent.com','github-releases.githubusercontent.com'],true);
}
function updFetch(): array {
    if(!extension_loaded('curl'))throw new DomainException('Estensione cURL non disponibile: importa il manifest firmato.');
    $url='https://github.com/'.UPDATE_REPO.'/releases/latest/download/streamcontrol-update.json';
    for($i=0;$i<5;$i++){
        if(!updTrustedUrl($url))throw new DomainException('Redirect release non autorizzato.');
        $data='';$location=null;$ch=curl_init($url);
        curl_setopt_array($ch,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>6,CURLOPT_USERAGENT=>'StreamControl update catalog',
            CURLOPT_HEADERFUNCTION=>static function($ch,$line)use(&$location){if(stripos($line,'Location:')===0)$location=trim(substr($line,9));return strlen($line);},
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$data){if(strlen($data)+strlen($chunk)>16384)return 0;$data.=$chunk;return strlen($chunk);}]);
        $ok=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
        if($ok===false)throw new DomainException('GitHub non raggiungibile o manifest troppo grande.');
        if($status>=300&&$status<400&&is_string($location)){
            if(str_starts_with($location,'/')&&!str_starts_with($location,'//'))$location='https://'.parse_url($url,PHP_URL_HOST).$location;
            $url=$location;continue;
        }
        if($status!==200)throw new DomainException('Manifest non trovato nelle Releases pubbliche di GitHub.');
        $out=json_decode($data,true,8);if(!is_array($out))throw new DomainException('Manifest GitHub non valido.');return $out;
    }
    throw new DomainException('Troppi redirect GitHub.');
}
// Caller holds the singleton catalog row lock. Never roll the catalog backwards.
function updPublish(array $envelope,array $c): string {
    if(!$c['public_key'])throw new DomainException('Configura prima la chiave pubblica.');
    $m=updManifest($envelope,$c['public_key']);
    if($c['version']&&version_compare($m['version'],$c['version'],'<'))throw new DomainException('Release precedente rifiutata.');
    if($c['version']===$m['version']&&$c['manifest_hash']!==$m['hash'])throw new DomainException('Versione già pubblicata con un pacchetto diverso.');
    q("UPDATE sc_update_catalog SET envelope=?,version=?,manifest_hash=?,checked_at=?,check_code='ok' WHERE id=1",
        [json_encode($m['envelope'],JSON_THROW_ON_ERROR),$m['version'],$m['hash'],time()]);
    q("UPDATE sc_update_jobs SET state='canceled',result_code='changed',finished_at=? WHERE state='queued' AND manifest_hash<>?",[time(),$m['hash']]);
    return $m['version'];
}
function updExpire(int $now): void {
    q("UPDATE sc_update_jobs SET state='expired',result_code='timeout',finished_at=? WHERE state='queued' AND expires_at<=?",[$now,$now]);
    q("UPDATE sc_update_jobs SET state='unknown',result_code='timeout',finished_at=? WHERE state='installing' AND claimed_at<=?",[$now,$now-1800]);
}
function updPending(string $agent): array|false {
    return q("SELECT * FROM sc_update_jobs WHERE agent_id=? AND state IN ('queued','installing') ORDER BY requested_at DESC,id DESC LIMIT 1",[$agent])->fetch();
}
// Compatibility is distinct from readiness: an eligible request may wait safely.
function updEligibility(array $a,array $catalog,int $now): string {
    if(!updVersion($a['version']??null))return 'unreported';
    if((int)($a['seen_at']??0)<$now-150)return 'stale';
    if(!updVersion($catalog['version']??null))return 'no_release';
    if($a['version']===$catalog['version'])return 'current';
    if(updNewer($a['version'],$catalog['version']))return 'ahead';
    if(empty($a['fingerprint'])||empty($catalog['fingerprint']))return 'key_missing';
    if($a['fingerprint']!==$catalog['fingerprint'])return 'key_mismatch';
    if(!in_array($a['mode']??null,['manual','auto'],true))return 'policy';
    return 'eligible';
}
function updEligible(array $a,array $catalog,int $now): bool {return updEligibility($a,$catalog,$now)==='eligible';}
// A read-only view of expiration also works if all agents and cron are offline.
// Actual state transitions are still performed transactionally by updExpire().
function updShownState(array $j,int $now): string {
    if($j['state']==='queued'&&(int)$j['expires_at']<=$now)return 'expired';
    if($j['state']==='installing'&&$j['claimed_at']!==null&&(int)$j['claimed_at']<=$now-1800)return 'unknown';
    return $j['state'];
}
function updQueue(string $agent,array $m,?array $actor,int $now): string {
    $id=randomToken(16);
    q("INSERT INTO sc_update_jobs(id,agent_id,version,manifest_hash,actor_id,actor_version,state,requested_at,expires_at) VALUES(?,?,?,?,?,?,'queued',?,?)",
        [$id,$agent,$m['version'],$m['hash'],$actor['id']??null,$actor['auth_version']??null,$now,$now+86400]);
    audit($actor?'user:'.$actor['id']:'system:updates','update.queued',$id);
    return $id;
}
function updActorValid(array $j): bool {
    if($j['actor_id']===null)return true;
    $u=q('SELECT role,enabled,reset_required,auth_version FROM sc_users WHERE id=?',[$j['actor_id']])->fetch();
    return $u&&$u['role']==='admin'&&$u['enabled']&&!$u['reset_required']&&(string)$u['auth_version']===(string)$j['actor_version'];
}
// One common central gate for offer, claim and the read-only dashboard diagnosis.
function updServerReadiness(string $id,int $now): string {
    $obs=q('SELECT state,recording,updated_at FROM sc_obs_status WHERE agent_id=?',[$id])->fetch();
    if(!$obs)return 'obs_missing';
    if($obs['state']!=='closed'||$obs['recording'])return 'obs_open';
    if(!is_string($obs['updated_at'])||strtotime($obs['updated_at'].' UTC')<$now-35)return 'obs_stale';
    if(obsPending($id))return 'obs_pending';
    if(q('SELECT id FROM sc_schedule_events WHERE agent_id=? AND canceled=0 AND prepare_at<=? AND close_at>=? LIMIT 1',[$id,$now+1800,$now-60])->fetchColumn())return 'event_near';
    $over=q('SELECT current_json FROM sc_override_state WHERE agent_id=?',[$id])->fetchColumn();
    if($over!==false&&$over!==null)return 'override';
    if(q("SELECT id FROM sc_override_commands WHERE agent_id=? AND status IN ('queued','dispatched') AND expires_at>? LIMIT 1",[$id,$now])->fetchColumn())return 'override_pending';
    $sync=q('SELECT synced_at,revision,ack_revision FROM sc_schedule_state WHERE agent_id=?',[$id])->fetch();
    if(!$sync||!is_string($sync['synced_at']))return 'schedule_missing';
    if($sync['ack_revision']===null||(string)$sync['ack_revision']!==(string)$sync['revision'])return 'schedule_revision';
    if(strtotime($sync['synced_at'].' UTC')<$now-75)return 'schedule_stale';
    return 'ready';
}
function updServerSafe(string $id,int $now): bool {return updServerReadiness($id,$now)==='ready';}
// Periodic independent catalog check, opt-in. Failure never replaces the last verified release.
function updRefreshCron(): void {
    global $db;
    // Do not install schema as a side effect of older deployments' cron.
    if(!(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_update_catalog'")->fetchColumn())return;
    $db->beginTransaction();
    try{q('SELECT id FROM sc_update_catalog WHERE id=1 FOR UPDATE')->fetchColumn();updExpire(time());$db->commit();}
    catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    $c=updCatalog();if(!$c['auto_refresh']||!$c['public_key']||(int)$c['checked_at']>time()-900)return;
    try{
        $env=updFetch();$db->beginTransaction();$fresh=q('SELECT * FROM sc_update_catalog WHERE id=1 FOR UPDATE')->fetch();
        if($fresh['auto_refresh']&&$fresh['fingerprint']===$c['fingerprint'])updPublish($env,$fresh);
        $db->commit();
    }catch(Throwable){
        if($db->inTransaction())$db->rollBack();
        q("UPDATE sc_update_catalog SET checked_at=?,check_code='error' WHERE id=1 AND fingerprint=?",[time(),$c['fingerprint']]);
    }
}
