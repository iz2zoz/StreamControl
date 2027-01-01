<?php
declare(strict_types=1);
const SCHEDULE_PHASES=['prepare'=>'Apri OBS e configura','start'=>'Avvia streaming','stop'=>'Termina streaming','close'=>'Chiudi OBS'];
const SCHEDULE_RESULTS=['ok'=>'Completato','failed'=>'Fallito','skipped'=>'Saltato','uncertain'=>'Da verificare'];
const SCHEDULE_CODES=['verified'=>'Stato verificato','already'=>'Già fermo / chiuso','not_allowed'=>'Condizioni di sicurezza non soddisfatte','connection'=>'OBS non raggiungibile','timeout'=>'Tempo scaduto','error'=>'Errore locale','changed'=>'Configurazione / istanza cambiata','disabled'=>'Nuovi avvii sospesi','expired'=>'Finestra di esecuzione scaduta','dependency'=>'Fase precedente non riuscita','lease'=>'Palinsesto non sufficientemente recente','manual'=>'Controllo manuale','canceled'=>'Evento annullato','not_owned'=>'Streaming o processo non riconosciuto come proprio','interrupted'=>'Esecuzione interrotta; nessun reinvio','keep_open'=>'OBS lasciato aperto','clock'=>'Orologio non verificato','conflict'=>'Altra diretta riservata'];
function ensureScheduleSchema(): void {
    global $db;
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_schedule_state','sc_schedule_events','sc_schedule_results','sc_override_state','sc_override_commands','sc_schedule_archive','sc_schedule_retries')")->fetchColumn();
    if($n===7)return;
    foreach(explode(';',(string)file_get_contents(__DIR__.'/schedule_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
}
function scheduleId($v): bool {return is_string($v)&&preg_match('/^[0-9a-f]{32}$/D',$v)===1;}
function scheduleInt($v,int $min,int $max,string $label): int {
    if(is_string($v)&&preg_match('/^\d{1,10}$/D',$v))$v=(int)$v;
    if(!is_int($v)||$v<$min||$v>$max)throw new DomainException($label.' non valido.');
    return $v;
}
function scheduleLocalInstant(string $value,DateTimeZone $zone): int {
    // Interpret the wall clock against all possible offsets. Reject both gap and fold.
    $wall=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$value,new DateTimeZone('UTC'));
    if(!$wall||$wall->format('Y-m-d\TH:i')!==$value)throw new DomainException('Data/orario non valido.');
    $t=$wall->getTimestamp();$offsets=[];
    $trans=$zone->getTransitions($t-172800,$t+172800);
    if(is_array($trans))foreach($trans as $tr)$offsets[(int)$tr['offset']]=true;
    else $offsets[$zone->getOffset($wall)]=true;
    $candidates=[];
    foreach(array_keys($offsets) as $offset){
        $utc=$t-$offset;
        if((new DateTimeImmutable('@'.$utc))->setTimezone($zone)->format('Y-m-d\TH:i')===$value)$candidates[]=$utc;
    }
    if(count($candidates)!==1)throw new DomainException('Orario inesistente o ambiguo nel cambio ora legale: '.$value.'. Scegli un altro orario.');
    return $candidates[0];
}
function scheduleOccurrences(string $start,string $repeat,string $until,DateTimeZone $zone,array $weekdays=[]): array {
    $first=scheduleLocalInstant($start,$zone);
    if($repeat==='none')return [$first];
    if(!in_array($repeat,['daily','weekly','monthly'],true))throw new DomainException('Ricorrenza non valida.');
    $day=substr($start,0,10);$clock=substr($start,11);
    $a=DateTimeImmutable::createFromFormat('!Y-m-d',$day,new DateTimeZone('UTC'));
    $b=DateTimeImmutable::createFromFormat('!Y-m-d',$until,new DateTimeZone('UTC'));
    if(!$a||!$b||$b->format('Y-m-d')!==$until||$b<$a||$b->getTimestamp()-$a->getTimestamp()>180*86400)
        throw new DomainException('Indica una fine ricorrenza entro 180 giorni dalla prima occorrenza.');
    $days=[];
    foreach($weekdays as $w)$days[]=scheduleInt($w,1,7,'Giorno settimana');
    if(!$days)$days=[(int)$a->format('N')];
    $out=[];
    for($d=$a;$d<=$b;$d=$d->modify('+1 day')){
        if($repeat==='weekly'&&!in_array((int)$d->format('N'),$days,true))continue;
        if($repeat==='monthly'&&$d->format('j')!==$a->format('j'))continue;
        $out[]=scheduleLocalInstant($d->format('Y-m-d').'T'.$clock,$zone);
    }
    if(!$out)throw new DomainException('Nessuna occorrenza corrisponde alla regola.');
    return $out;
}
function scheduleTimes(int $start,int $duration,int $prep,int $lead,int $tail,int $close): array {
    if($prep<$lead+2)throw new DomainException('La preparazione deve precedere lo start encoder di almeno 2 minuti.');
    if($close<1)throw new DomainException('Attendi almeno 1 minuto dopo lo stop prima della chiusura.');
    $end=$start+$duration*60;
    return ['start_at'=>$start,'end_at'=>$end,'prepare_at'=>$start-$prep*60,'stream_at'=>$start-$lead*60,'stop_at'=>$end+$tail*60,'close_at'=>$end+($tail+$close)*60];
}
function scheduleOverlap(array $a,array $b): bool {
    // Extra margin for verification of close, even when close is not requested.
    return $a['prepare_at']<$b['close_at']+60&&$b['prepare_at']<$a['close_at']+60;
}
function scheduleWire(array $r,bool $retryProtocol=false): array {
    return ['id'=>$r['id'],'revision'=>(int)$r['revision'],'title'=>$r['title'],'profile'=>$r['profile_name'],'collection'=>$r['collection_name'],
        'start_at'=>(int)$r['start_at'],'end_at'=>(int)$r['end_at'],'prepare_at'=>(int)$r['prepare_at'],'stream_at'=>(int)$r['stream_at'],
        'stop_at'=>(int)$r['stop_at'],'close_at'=>(int)$r['close_at'],'close_obs'=>(bool)$r['close_obs'],'canceled'=>(bool)$r['canceled']||!empty($r['consumed'])||(!$retryProtocol&&!empty($r['retry_only'])),'retry_only'=>!empty($r['retry_only']),'archived'=>!empty($r['archived_at']),'consumed'=>!empty($r['consumed'])];
}
function scheduleBump(string $agent): void {
    q('INSERT INTO sc_schedule_state(agent_id,revision) VALUES(?,1) ON DUPLICATE KEY UPDATE revision=revision+1',[$agent]);
}
function scheduleResultNormalize($r): ?array {
    if(!is_array($r)||!scheduleId($r['event_id']??null)||!is_int($r['revision']??null)||$r['revision']<1||$r['revision']>2147483647||
      !is_string($r['phase']??null)||!isset(SCHEDULE_PHASES[$r['phase']])||
      !is_string($r['outcome']??null)||!isset(SCHEDULE_RESULTS[$r['outcome']])||
      !is_string($r['code']??null)||!isset(SCHEDULE_CODES[$r['code']])||
      !is_int($r['at']??null)||$r['at']<946684800||$r['at']>4102444800)return null;
    return array_intersect_key($r,array_flip(['event_id','revision','phase','outcome','code','at']));
}
function scheduleResultKey(array $r): string {return $r['event_id'].':'.$r['revision'].':'.$r['phase'];}
function scheduleDate(int $epoch,string $format='d/m/Y H:i'): string {
    global $cfg;
    return (new DateTimeImmutable('@'.$epoch))->setTimezone(new DateTimeZone($cfg['timezone']))->format($format);
}

// The previous terminal receipts are immutable. Explicit recovery grants a
// new revision of the same event, which cannot execute on an unattended cache.
function scheduleRetryReason(array $e,array $phases,?array $job,int $now,bool $enabled): string {
    if(!empty($e['canceled'])||!empty($e['archived_at'])||!empty($e['unsafe_retry']))return 'not_owned';
    if(!$enabled)return 'disabled';
    if($now<(int)$e['prepare_at']||$now+180>=(int)$e['stop_at'])return 'expired';
    if($job&&($job['status']!=='ready'||in_array($job['remote_status']??'', ['active','live','liveStarting','testing','testStarting','complete','revoked','missing'],true)))return 'not_allowed';
    foreach($phases as $phase=>$r){
        if(($phase==='start'&&in_array($r['outcome'],['ok','uncertain'],true))||($r['outcome']==='skipped'&&in_array($r['code']??'',['manual','canceled'],true)))return 'not_owned';
    }
    $failed=in_array($phases['prepare']['outcome']??'', ['failed','skipped','uncertain'],true)||in_array($phases['start']['outcome']??'', ['failed','skipped'],true);
    return $failed||!empty($e['retry_only'])?'accepted':'not_allowed';
}
function scheduleRetryContext(array $e): array {
    $id=$e['id'];
    $e['archived_at']=q('SELECT archived_at FROM sc_schedule_archive WHERE event_id=?',[$id])->fetchColumn()?:null;
    $e['retry_only']=(bool)q('SELECT request_id FROM sc_schedule_retries WHERE event_id=? AND revision=?',[$id,$e['revision']])->fetchColumn();
    $e['unsafe_retry']=(bool)q("SELECT 1 FROM sc_schedule_results WHERE event_id=? AND ((phase='start' AND outcome IN ('ok','uncertain')) OR (outcome='skipped' AND code IN ('manual','canceled'))) LIMIT 1",[$id])->fetchColumn();
    return $e;
}
function scheduleRetryGrant(string $agent,array $request,int $now,bool $enabled,?array $override): array {
    $id=$request['event_id'];
    $event=q('SELECT * FROM sc_schedule_events WHERE id=? AND agent_id=? FOR UPDATE',[$id,$agent])->fetch();
    if(!$event||(int)$event['revision']!==$request['revision']||(int)$event['revision']>=2147483647)return ['code'=>'changed'];
    $e=scheduleRetryContext($event);
    $active=$override['current']??null;
    if($active&&($active['event_id']!==$id||$active['revision']!==(int)$event['revision']))return ['code'=>'conflict'];
    if($active&&!empty($e['retry_only'])&&$active['mode']!=='fault')return ['code'=>'busy'];
    $queued=q("SELECT * FROM sc_override_commands WHERE agent_id=? AND status='queued' AND expires_at>? LIMIT 1",[$agent,$now])->fetch();
    if($queued&&($queued['id']!==$request['id']||$queued['event_id']!==$id||(int)$queued['revision']!==$request['revision']||$queued['action']!=='retry_now'||empty($override['remote'])||$queued['expected_token']!==($override['token']??null)))return ['code'=>'busy'];
    // A replay of an old request ID cannot mint another revision.
    if(q('SELECT 1 FROM sc_schedule_retries WHERE request_id=?',[$request['id']])->fetchColumn())return ['code'=>'changed'];
    $phases=array_column(q('SELECT * FROM sc_schedule_results WHERE event_id=? AND revision=?',[$id,$event['revision']])->fetchAll(),null,'phase');
    $job=ytJob($id);$code=scheduleRetryReason($e,$phases,$job,$now,$enabled);
    if($code!=='accepted')return ['code'=>$code];
    if($job&&($template=ytTemplate($job['template_id']))){
        $until=(int)$event['close_at']+60;
        $others=q("SELECT e.id,e.prepare_at,e.close_at,os.current_json FROM sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id JOIN sc_schedule_events e ON e.id=j.event_id LEFT JOIN sc_override_state os ON os.agent_id=e.agent_id WHERE t.channel_id=? AND t.stream_id=? AND e.agent_id<>? AND e.id<>? AND e.canceled=0 AND ((e.prepare_at<? AND e.close_at>?) OR os.current_json IS NOT NULL)",
            [$template['channel_id'],$template['stream_id'],$agent,$id,$until,$now-60])->fetchAll();
        foreach($others as $other){
            $o=overrideDecode($other['current_json']);
            if(((int)$other['prepare_at']<$until&&(int)$other['close_at']>$now-60)||($o&&$o['event_id']===$other['id']))return ['code'=>'conflict'];
        }
    }
    $rev=(int)$event['revision']+1;
    q('UPDATE sc_schedule_events SET revision=?,modified_at=UTC_TIMESTAMP() WHERE id=?',[$rev,$id]);
    q('INSERT INTO sc_schedule_retries(event_id,revision,request_id,authorized_at) VALUES(?,?,?,?)',[$id,$rev,$request['id'],$now]);
    scheduleBump($agent);
    audit('agent:'.$agent,'schedule.retry',$id);
    return ['grant'=>['id'=>$request['id'],'event_id'=>$id,'revision'=>$rev],'code'=>'accepted'];
}
require_once __DIR__.'/schedule_override.php';

// Archiving affects display only: the row and journal remain valid for delayed
// receipts, and no existing YouTube broadcast or local cache is deleted.
function schedulePast(array $e,int $now): bool {return (int)$e['close_at']<=$now;}
function scheduleArchive(array $e,int $now): void {
    if(!schedulePast($e,$now))throw new DomainException('Puoi rimuovere soltanto eventi conclusi.');
    $active=overrideDecode(overrideState($e['agent_id'])['current_json']??null);
    if(($active&&$active['event_id']===$e['id'])||q("SELECT id FROM sc_override_commands WHERE event_id=? AND status='queued' AND expires_at>?",[$e['id'],$now])->fetchColumn())
        throw new DomainException('Evento riservato da un override: verifica la regia.');
    q('INSERT IGNORE INTO sc_schedule_archive(event_id,archived_at) VALUES(?,?)',[$e['id'],$now]);
}
