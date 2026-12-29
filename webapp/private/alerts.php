<?php
declare(strict_types=1);
require_once __DIR__.'/alerts_rules.php';
// Safe diagnostic references, usable even when the hosting PHP log is unavailable.
// Exception messages, SQL statements, request data, credentials and absolute paths
// are deliberately excluded from both the page and worker responses.
final class AlertScanException extends RuntimeException {
    public readonly string $diagnostic;
    public function __construct(string $stage,Throwable $cause){
        if(!preg_match('/^[a-z_]{1,32}$/D',$stage))$stage='unknown';
        $code='PHP';
        if($cause instanceof PDOException){
            $info=$cause->errorInfo??[];
            $state=(string)($info[0]??$cause->getCode());
            $number=(string)($info[1]??'');
            $code='DB';
            if(preg_match('/^[0-9A-Z]{5}$/D',$state))$code.=' '.$state;
            if(preg_match('/^[0-9]{1,6}$/D',$number))$code.=' / '.$number;
        }elseif($cause instanceof TypeError)$code='TYPE';
        elseif($cause instanceof Error)$code='RUNTIME';
        $this->diagnostic='AL-'.$stage.' · '.$code;
        parent::__construct('Controllo allarmi non riuscito ('.$this->diagnostic.').',0,$cause);
    }
}
function alStage(string $stage,callable $fn): mixed {
    try{return $fn();}
    catch(AlertScanException|DomainException $e){throw $e;}
    catch(Throwable $e){throw new AlertScanException($stage,$e);}
}
function alDiagnostic(Throwable $e,string $fallback='manual'): string {
    $safe=$e instanceof AlertScanException?$e:new AlertScanException($fallback,$e);
    $cause=$safe->getPrevious()??$e;
    error_log('StreamControl alerts: '.$safe->diagnostic.' at '.basename($cause->getFile()).':'.$cause->getLine());
    return $safe->diagnostic;
}

function ensureAlertsSchema(): void {
    global $db;
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_alert_settings','sc_alert_rules','sc_alert_incidents','sc_alert_outbox','sc_alert_ack')")->fetchColumn();
    if($n!==5)foreach(explode(';',(string)file_get_contents(__DIR__.'/alerts_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
    q('INSERT IGNORE INTO sc_alert_settings(id,created_at) VALUES(1,?)',[time()]);
}
function alSettings(): array {return q('SELECT * FROM sc_alert_settings WHERE id=1')->fetch();}
function alLockName(): string {global $cfg;return 'sc_alerts_'.substr(hash('sha256',$cfg['db_name']),0,40);}
function alLock(): void {if(!(int)q('SELECT GET_LOCK(?,2)',[alLockName()])->fetchColumn())throw new DomainException('Monitoraggio già in corso. Riprova tra poco.');}
function alUnlock(): void {q('SELECT RELEASE_LOCK(?)',[alLockName()]);}
function alKeySecret(): string {global $key;return hash_hmac('sha256','sc-alerts-v1',$key,true);}
function alRules(): array {
    $out=[];foreach(q('SELECT * FROM sc_alert_rules')->fetchAll() as $r)$out[$r['scope']][$r['kind']]=$r;return $out;
}
function alChannelEnabled(array $settings,string $channel): bool {
    return $channel==='telegram'?(bool)$settings['telegram_enabled']&&!empty($settings['telegram_secret'])&&alValidChat($settings['telegram_chat']):
        ($channel==='email'&&(bool)$settings['email_enabled']&&alValidAddress($settings['email_from'])&&alValidAddress($settings['email_to']));
}
function alSignals(array $settings,int $now,bool $cron=false): array {
    $signals=[];$agents=[];$overrides=[];
    $agentRows=alStage('read_agents',static fn()=>q("SELECT a.id,a.label,UNIX_TIMESTAMP(a.created_at) created_epoch,UNIX_TIMESTAMP(a.last_seen) last_seen_epoch,
        o.state obs_state,UNIX_TIMESTAMP(o.updated_at) obs_epoch,d.payload,UNIX_TIMESTAMP(d.updated_at) details_epoch,
        ov.current_json FROM sc_agents a LEFT JOIN sc_obs_status o ON o.agent_id=a.id LEFT JOIN sc_obs_details d ON d.agent_id=a.id
        LEFT JOIN sc_override_state ov ON ov.agent_id=a.id WHERE a.revoked_at IS NULL")->fetchAll());
    foreach($agentRows as $a){
        $a['details']=is_string($a['payload'])?obsDetailsNormalize(json_decode($a['payload'],true)):null;
        $agents[$a['id']]=$a;$overrides[$a['id']]=overrideDecode($a['current_json']);
        foreach(alAgentSignals($a,$now) as $s)$signals[$s['key']]=$s;
    }
    // Inspect current/recent occurrences, plus future YouTube errors and active overrides.
    // An upgrade never opens alarms for events already ended before monitoring was installed.
    $floor=max((int)$settings['created_at'],$now-86400);
    // Resolve the validated override IDs in PHP. Avoid JSON functions and
    // mixed ascii/utf8mb4 comparisons in SQL on shared-hosting databases.
    $overrideIds=[];
    foreach($overrides as $o)if($o!==null)$overrideIds[$o['event_id']]=$o['event_id'];
    $extra=$overrideIds?' OR e.id IN ('.implode(',',array_fill(0,count($overrideIds),'?')).')':'';
    $parameters=array_merge([$now,$floor,$floor,$floor],array_values($overrideIds));
    $events=alStage('read_events',static fn()=>q("SELECT e.*,j.status yt_status,j.remote_status yt_remote_status,ai.event_id alert_tracked,p.outcome prepare_outcome,p.code prepare_code,
        s.outcome start_outcome,s.code start_code,s.observed_at start_observed,z.outcome stop_outcome
        FROM sc_schedule_events e JOIN sc_agents a ON a.id=e.agent_id AND a.revoked_at IS NULL
        LEFT JOIN sc_yt_jobs j ON j.event_id=e.id
        LEFT JOIN (SELECT DISTINCT event_id FROM sc_alert_incidents WHERE active_key IS NOT NULL AND event_id IS NOT NULL) ai ON ai.event_id=e.id
        LEFT JOIN sc_schedule_results p ON p.event_id=e.id AND p.revision=e.revision AND p.phase='prepare'
        LEFT JOIN sc_schedule_results s ON s.event_id=e.id AND s.revision=e.revision AND s.phase='start'
        LEFT JOIN sc_schedule_results z ON z.event_id=e.id AND z.revision=e.revision AND z.phase='stop'
        WHERE e.canceled=0 AND ((e.prepare_at<=? AND e.close_at>=?) OR (e.close_at>=? AND (j.status IN ('error','uncertain') OR (j.status='ready' AND j.remote_status IN ('complete','missing','revoked')))) OR (e.close_at>=? AND ai.event_id IS NOT NULL) $extra)",$parameters)->fetchAll());
    foreach($events as $e){
        if(!isset($agents[$e['agent_id']]))continue; // Agent associated concurrently; next scan will include it.
        $o=$overrides[$e['agent_id']]??null;
        $matches=$o&&$o['event_id']===$e['id']&&(int)$o['revision']===(int)$e['revision'];
        $inWindow=(int)$e['prepare_at']<=$now&&(int)$e['close_at']>=$floor;
        $ytError=(int)$e['close_at']>=$floor&&(in_array($e['yt_status'],['error','uncertain'],true)||($e['yt_status']==='ready'&&in_array($e['yt_remote_status'],['complete','missing','revoked'],true)));
        $tracked=(int)$e['close_at']>=$floor&&$e['alert_tracked']!==null;
        if(!$matches&&!$inWindow&&!$ytError&&!$tracked)continue;
        foreach(alEventSignals($agents[$e['agent_id']],$e,$o,$now) as $s){
            if(!$matches&&!$inWindow&&$s['kind']!=='youtube_error')continue;
            $signals[$s['key']]=$s;
        }
    }
    $late=alCronLate($settings,$now);
    $s=alSignal('cron_late',null,null,$late,$late?($cron?'Passaggio automatico ripreso dopo un ritardo; il prossimo controllo confermerà la regolarità.':'Intervallo atteso superato; controlla la pianificazione cron.'):'Passaggi cron regolari.');
    $signals[$s['key']]=$s;
    return $signals;
}
function alQueue(array $incident,string $transition,array $settings,array $rules,int $now): void {
    if(q('SELECT incident_id FROM sc_alert_ack WHERE incident_id=?',[$incident['id']])->fetchColumn())return;
    $rule=alRule($rules,$incident['agent_id'],$incident['kind']);
    foreach(['telegram','email'] as $channel){
        if(!$rule['monitor']||!$rule[$channel]||!alChannelEnabled($settings,$channel))continue;
        if($transition==='recovered'&&!q("SELECT id FROM sc_alert_outbox WHERE incident_id=? AND transition='opened' AND channel=? AND status='sent' AND config_version=?",
            [$incident['id'],$channel,$settings['config_version']])->fetchColumn())continue;
        q('INSERT IGNORE INTO sc_alert_outbox(incident_id,transition,channel,config_version,next_at,updated_at) VALUES(?,?,?,?,?,?)',
            [$incident['id'],$transition,$channel,$settings['config_version'],$now,$now]);
    }
}
function alReconcile(array $signals,array $settings,array $rules,int $now): array {
    $opened=0;$closed=0;$active=[];
    foreach(q('SELECT * FROM sc_alert_incidents WHERE active_key IS NOT NULL')->fetchAll() as $i)$active[$i['active_key']]=$i;
    foreach($signals as $key=>$s){
        $rule=alRule($rules,$s['agent_id'],$s['kind']);
        if(!$rule['monitor']||$s['active']!==true)continue;
        if(isset($active[$key])){
            $i=$active[$key];q('UPDATE sc_alert_incidents SET detail=?,seen_at=? WHERE id=?',[$s['detail'],$now,$i['id']]);
        }else{
            global $db;
            q('INSERT INTO sc_alert_incidents(active_key,kind,agent_id,event_id,agent_label,event_label,detail,opened_at,seen_at) VALUES(?,?,?,?,?,?,?,?,?)',
                [$key,$s['kind'],$s['agent_id'],$s['event_id'],$s['agent_label'],$s['event_label'],$s['detail'],$now,$now]);
            $i=$s+['id'=>$db->lastInsertId()];$opened++;
        }
        alQueue($i,'opened',$settings,$rules,$now);
    }
    foreach($active as $key=>$i){
        $s=$signals[$key]??null;$rule=alRule($rules,$i['agent_id'],$i['kind']);
        if($rule['monitor']&&$s&&$s['active']!==false)continue; // Unknown remains open, never a false recovery.
        $reason=!$rule['monitor']?'disabled':($s?$s['clear']:'ended');
        q('UPDATE sc_alert_incidents SET active_key=NULL,resolved_at=?,resolution=?,seen_at=? WHERE id=?',[$now,$reason,$now,$i['id']]);
        q("UPDATE sc_alert_outbox SET status='skipped',updated_at=? WHERE incident_id=? AND transition='opened' AND status='queued'",[$now,$i['id']]);
        if($reason==='recovered')alQueue($i,'recovered',$settings,$rules,$now);
        $closed++;
    }
    return ['opened'=>$opened,'closed'=>$closed];
}
function alText(array $i,string $transition): string {
    $title=ALERT_KINDS[$i['kind']][0]??'Allarme';
    $text='StreamControl · '.($transition==='recovered'?'RIPRISTINO':(ALERT_KINDS[$i['kind']][1]==='critical'?'CRITICO':'ATTENZIONE'))."\n".$title;
    if($i['agent_label']!=='')$text.="\nRegia: ".$i['agent_label'];
    if($i['event_label']!=='')$text.="\nEvento: ".$i['event_label'];
    $text.="\nIncidente #".$i['id'].' · aperto '.scheduleDate((int)$i['opened_at']);
    if($transition==='recovered')$text.="\nCondizione rientrata al controllo successivo.";
    else $text.="\n".$i['detail'];
    global $cfg;
    return $text."\n".rtrim($cfg['base_url'],'/').'/alerts.php';
}
function alDeliver(array $settings,string $channel,string $message): string {
    if(!alChannelEnabled($settings,$channel))return 'skipped';
    // Mocking is only possible from a dedicated CLI test fixture, never from a web request.
    if(PHP_SAPI==='cli'&&defined('SC_ALERT_TEST')&&isset($GLOBALS['scAlertTransport']))return ($GLOBALS['scAlertTransport'])($channel,$message);
    if($channel==='email'){
        if(!function_exists('mail'))return 'failed';
        // Fixed headers, one fully validated address per field, no shell parameters.
        $ok=@mail($settings['email_to'],'StreamControl - Notifica',chunk_split(base64_encode($message)),
            ['From'=>$settings['email_from'],'MIME-Version'=>'1.0','Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64']);
        return $ok?'sent':'retry';
    }
    if(!extension_loaded('curl'))return 'failed';
    try{$token=unseal($settings['telegram_secret'],alKeySecret());}catch(Throwable){return 'failed';}
    if(!alValidToken($token))return 'failed';
    $curl=curl_init('https://api.telegram.org/bot'.$token.'/sendMessage');if(!$curl)return 'failed';
    $response='';
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['chat_id'=>$settings['telegram_chat'],'text'=>$message],JSON_THROW_ON_ERROR),
        CURLOPT_HTTPHEADER=>['Content-Type: application/json'],CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>5,
        CURLOPT_WRITEFUNCTION=>static function($ch,string $part)use(&$response){if(strlen($response)+strlen($part)>65536)return 0;$response.=$part;return strlen($part);}]);
    $ok=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);
    if($ok===false)return 'uncertain'; // No silent retry after an ambiguous send.
    $result=json_decode($response,true);
    if($status>=200&&$status<300&&($result['ok']??false)===true)return 'sent';
    if($status===429)return 'retry';
    return $status>=400&&$status<500?'failed':'uncertain';
}
function alDispatch(array $settings,array $rules,int $now): array {
    // An interrupted process may have sent a notification; do not resend it on restart.
    q("UPDATE sc_alert_outbox SET status='uncertain',updated_at=? WHERE status='sending'",[$now]);
    $counts=['sent'=>0,'failed'=>0,'uncertain'=>0,'skipped'=>0,'retry'=>0];
    $rows=q("SELECT n.id AS notification_id,n.transition,n.channel,n.config_version,n.attempts,i.* FROM sc_alert_outbox n
        JOIN sc_alert_incidents i ON i.id=n.incident_id WHERE n.status='queued' AND n.next_at<=? ORDER BY (i.kind IN ('prepare_failed','start_failed','stream_interrupted','youtube_error')) DESC,(n.transition='opened') DESC,n.id LIMIT 4",[$now])->fetchAll();
    foreach($rows as $i){
        $id=$i['notification_id'];$ch=$i['channel'];$rule=alRule($rules,$i['agent_id'],$i['kind']);
        $obsolete=false;
        if($i['transition']==='opened'&&$i['event_id']!==null){
            $ev=q('SELECT revision,agent_id,canceled FROM sc_schedule_events WHERE id=?',[$i['event_id']])->fetch();
            $obsolete=!$ev||$ev['canceled']||$ev['agent_id']!==$i['agent_id']||$i['active_key']!==alKey($i['kind'],$i['agent_id'],$i['event_id'],(int)$ev['revision']);
        }
        if($obsolete||q('SELECT incident_id FROM sc_alert_ack WHERE incident_id=?',[$i['id']])->fetchColumn()||(int)$i['config_version']!==(int)$settings['config_version']||!$rule['monitor']||!$rule[$ch]||!alChannelEnabled($settings,$ch)
            ||($i['transition']==='opened'&&$i['active_key']===null)
            ||($i['agent_id']!==null&&!q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL',[$i['agent_id']])->fetchColumn())){
            q("UPDATE sc_alert_outbox SET status='skipped',updated_at=? WHERE id=?",[$now,$id]);$counts['skipped']++;continue;
        }
        q("UPDATE sc_alert_outbox SET status='sending',attempts=attempts+1,updated_at=? WHERE id=?",[$now,$id]);
        try{$result=alDeliver($settings,$ch,alText($i,$i['transition']));}catch(Throwable){$result='uncertain';}
        if($result==='retry'&&(int)$i['attempts']<2){q("UPDATE sc_alert_outbox SET status='queued',next_at=?,updated_at=? WHERE id=?",[$now+300,$now,$id]);$counts['retry']++;continue;}
        if($result==='retry')$result='failed';
        if(!in_array($result,['sent','failed','uncertain','skipped'],true))$result='uncertain';
        q('UPDATE sc_alert_outbox SET status=?,updated_at=? WHERE id=?',[$result,$now,$id]);$counts[$result]++;
    }
    return $counts;
}
function alRun(bool $cron,int $now=0): array {
    global $db;
    $now=$now?:time();
    if(!alStage('schema_accounts',static fn()=>ensureAccountsSchema()))throw new DomainException('Schema utenti non inizializzato.');
    alStage('schema_obs',static fn()=>ensureObsSchema());
    alStage('schema_youtube',static fn()=>ensureYoutubeSchema());
    alStage('schema_alerts',static fn()=>ensureAlertsSchema());
    alStage('lock',static fn()=>alLock());
    try{
        $settings=alStage('settings',static fn()=>alSettings());$rules=alStage('rules',static fn()=>alRules());
        $signals=alStage('signals',static fn()=>alSignals($settings,$now,$cron));
        $result=alStage('persist',static function()use($db,$signals,$settings,$rules,$now,$cron){
            $db->beginTransaction();
            try{
                $result=alStage('incidents',static fn()=>alReconcile($signals,$settings,$rules,$now));
                q('UPDATE sc_alert_settings SET last_scan=?,last_cron=IF(?=1,?,last_cron) WHERE id=1',[$now,(int)$cron,$now]);
                // Retain closed history for 90 days; never purge open incidents.
                q("DELETE FROM sc_alert_incidents WHERE resolved_at<? AND NOT EXISTS(SELECT 1 FROM sc_alert_outbox n WHERE n.incident_id=sc_alert_incidents.id AND n.status IN ('queued','sending')) ORDER BY id LIMIT 500",[$now-90*86400]);
                $db->commit();
                return $result;
            }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
        });
        return $result+alStage('dispatch',static fn()=>alDispatch($settings,$rules,$now));
    }finally{
        try{alUnlock();}catch(Throwable $e){alDiagnostic($e,'unlock');}
    }
}
function alSummary(int $now): array {
    $s=alSettings();
    $open=q("SELECT kind,COUNT(*) n FROM sc_alert_incidents WHERE active_key IS NOT NULL AND NOT EXISTS(SELECT 1 FROM sc_alert_ack k WHERE k.incident_id=sc_alert_incidents.id) GROUP BY kind")->fetchAll();
    $count=0;$critical=0;foreach($open as $r){$count+=(int)$r['n'];if((ALERT_KINDS[$r['kind']][1]??'')==='critical')$critical+=(int)$r['n'];}
    $pending=(int)q("SELECT COUNT(*) FROM sc_alert_outbox WHERE status IN ('queued','sending')")->fetchColumn();
    $deliveryErrors=(int)q("SELECT COUNT(*) FROM sc_alert_outbox WHERE status IN ('failed','uncertain') AND updated_at>=? AND NOT EXISTS(SELECT 1 FROM sc_alert_ack k WHERE k.incident_id=sc_alert_outbox.incident_id)",[$now-86400])->fetchColumn();
    return ['open'=>$count,'critical'=>$critical,'late'=>alCronLate($s,$now),'last_scan'=>$s['last_scan'],'last_cron'=>$s['last_cron'],
        'pending'=>$pending,'delivery_errors'=>$deliveryErrors];
}

// Only historical event alarms can be acknowledged without a verified new
// sample. Keep the active key internally to prevent reopening the same fault
// every cron pass. Live, offline and cron alarms are never silenced.
function alCanAcknowledge(array $i,int $now): bool {
    if($i['active_key']===null||$i['event_id']===null||!in_array($i['kind'],['prepare_failed','start_failed','youtube_error'],true))return false;
    $e=q('SELECT * FROM sc_schedule_events WHERE id=? AND agent_id=?',[$i['event_id'],$i['agent_id']])->fetch();
    if(!$e||!schedulePast($e,$now))return false;
    $o=overrideDecode(overrideState($e['agent_id'])['current_json']??null);
    if($o&&$o['event_id']===$e['id'])return false;
    return !q("SELECT id FROM sc_override_commands WHERE event_id=? AND status='queued' AND expires_at>?",[$e['id'],$now])->fetchColumn();
}
function alAcknowledge(string $id,int $now): bool {
    if(!preg_match('/^[0-9]{1,18}$/D',$id))throw new DomainException('Incidente non valido.');
    $i=q('SELECT * FROM sc_alert_incidents WHERE id=? FOR UPDATE',[$id])->fetch();
    if(!$i||!alCanAcknowledge($i,$now))throw new DomainException('Solo anomalie di eventi conclusi, senza override, possono essere chiuse manualmente. Per i guasti attivi esegui un nuovo controllo.');
    $n=q('INSERT IGNORE INTO sc_alert_ack(incident_id,acknowledged_at) VALUES(?,?)',[$id,$now])->rowCount();
    q("UPDATE sc_alert_outbox SET status='skipped',updated_at=? WHERE incident_id=? AND status='queued'",[$now,$id]);
    return $n===1;
}
function alPurgeClosed(): int {
    return q("DELETE FROM sc_alert_incidents WHERE active_key IS NULL AND NOT EXISTS(SELECT 1 FROM sc_alert_outbox n WHERE n.incident_id=sc_alert_incidents.id AND n.status IN ('queued','sending')) ORDER BY id LIMIT 1000")->rowCount();
}
