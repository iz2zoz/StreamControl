<?php
declare(strict_types=1);
const OVERRIDE_MODES=['hold'=>'Avvio sospeso','start'=>'Avvio manuale','rearm'=>'Ripresa automazione','extend'=>'Prolungamento','stop'=>'Stop manuale','fault'=>'Verifica necessaria'];
const OVERRIDE_ACTIONS=['hold'=>'Sospendi avvio','start_now'=>'Avvia ora','stop_now'=>'Termina ora','extend'=>'Prolunga','resume'=>'Ripristina automazione','retry_now'=>'Recupera e avvia'];
const OVERRIDE_CODES=['accepted'=>'Acquisito dalla macchina','disabled'=>'Consenso non disponibile','expired'=>'Richiesta scaduta','changed'=>'Contesto cambiato','busy'=>'Regia occupata','conflict'=>'Altra diretta riservata','not_allowed'=>'Condizioni di sicurezza','not_owned'=>'Evento/stream non riconosciuto'];
function overrideActionValid($action,$minutes): bool {
    return is_string($action)&&isset(OVERRIDE_ACTIONS[$action])&&is_int($minutes)&&($action==='extend'?($minutes>=0&&$minutes<=720):$minutes===0);
}
function overrideCurrent($v): ?array {
    if(!is_array($v)||!scheduleId($v['event_id']??null)||!is_int($v['revision']??null)||$v['revision']<1||$v['revision']>2147483647||
        !is_string($v['mode']??null)||!isset(OVERRIDE_MODES[$v['mode']])||!is_int($v['at']??null)||$v['at']<946684800||$v['at']>4102444800||
        !is_int($v['until']??null)||$v['until']<0||$v['until']>4102444800)return null;
    if(isset($v['shifted'])&&!is_bool($v['shifted']))return null;
    return array_intersect_key($v,array_flip(['event_id','revision','mode','at','until','shifted']));
}
function overrideNormalize($v): ?array {
    if(!is_array($v)||!scheduleId($v['token']??null)||!is_bool($v['remote']??null)||!array_key_exists('current',$v)||!array_key_exists('receipt',$v))return null;
    $current=$v['current']===null?null:overrideCurrent($v['current']);if($v['current']!==null&&$current===null)return null;
    $r=$v['receipt'];
    if($r!==null&&(!is_array($r)||!scheduleId($r['id']??null)||!in_array($r['outcome']??null,['accepted','rejected'],true)||
        !is_string($r['code']??null)||!isset(OVERRIDE_CODES[$r['code']])||($r['outcome']==='accepted')!==($r['code']==='accepted')))return null;
    return ['token'=>$v['token'],'remote'=>$v['remote'],'current'=>$current,'receipt'=>$r];
}
function overrideDecode($json): ?array {
    return is_string($json)?overrideCurrent(json_decode($json,true)):null;
}
function overrideState(string $agent): ?array {
    $s=q('SELECT * FROM sc_override_state WHERE agent_id=?',[$agent])->fetch();
    return $s?:null;
}
function overrideExpire(string $agent,int $now): void {
    q("UPDATE sc_override_commands SET status='expired',code='expired',updated_at=UTC_TIMESTAMP() WHERE agent_id=? AND status='queued' AND expires_at<=?",[$agent,$now]);
}
function overrideSync(string $agent,array $v,int $now,bool $planCurrent): ?array {
    // Caller holds the assigned agent row lock. No commands from other agents.
    $old=overrideState($agent);
    $active=$v['current'];
    if($active&&!q('SELECT id FROM sc_schedule_events WHERE id=? AND agent_id=? AND revision>=?',[$active['event_id'],$agent,$active['revision']])->fetchColumn())
        throw new DomainException('Override event scope invalid.');
    $json=$active?json_encode($active,JSON_THROW_ON_ERROR):null;
    q('INSERT INTO sc_override_state(agent_id,token,remote_enabled,current_json,synced_at) VALUES(?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE token=VALUES(token),remote_enabled=VALUES(remote_enabled),current_json=VALUES(current_json),synced_at=VALUES(synced_at)',
        [$agent,$v['token'],(int)$v['remote'],$json]);
    if(($old&&$old['token']!==$v['token'])||(!$old&&$active))audit('agent:'.$agent,'override.state',$active['event_id']??(overrideDecode($old['current_json'])['event_id']??$agent));
    overrideExpire($agent,$now);
    if($r=$v['receipt']){
        $changed=q("UPDATE sc_override_commands SET status=?,code=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND agent_id=? AND status IN ('queued','expired')",[$r['outcome'],$r['code'],$r['id'],$agent])->rowCount();
        if($changed)audit('agent:'.$agent,'override.'.$r['outcome'],$r['id']);
    }
    if(!$v['remote']||!$planCurrent)return null;
    // A changed generation rejects stale commands; don't offer them again.
    q("UPDATE sc_override_commands SET status='rejected',code='changed',updated_at=UTC_TIMESTAMP() WHERE agent_id=? AND status='queued' AND expected_token<>?",[$agent,$v['token']]);
    $c=q("SELECT c.* FROM sc_override_commands c JOIN sc_schedule_events e ON e.id=c.event_id AND e.agent_id=c.agent_id WHERE c.agent_id=? AND c.status='queued' AND c.expires_at>? AND e.canceled=0 AND e.revision=c.revision ORDER BY c.created_at,c.id LIMIT 1",[$agent,$now])->fetch();
    return $c?['id'=>$c['id'],'event_id'=>$c['event_id'],'revision'=>(int)$c['revision'],'expected'=>$c['expected_token'],'action'=>$c['action'],'minutes'=>(int)$c['minutes'],'expires_at'=>(int)$c['expires_at']]:null;
}
// Use exactly the same server-side availability checks for rendering and POST.
// The agent still owns the final checks of clock, journal and OBS identity.
function overrideAvailability(array $event,?array $state,array $phases,?array $job,?array $plan,bool $queued,string $agentVersion,int $now): array {
    $id=$event['id'];$active=overrideDecode($state['current_json']??null);
    $own=$active&&$active['event_id']===$id&&$active['revision']===(int)$event['revision'];
    $all=static fn(string $reason)=>array_fill_keys(array_keys(OVERRIDE_ACTIONS),$reason);
    if(!$state||strtotime($state['synced_at'].' UTC')<$now-20)return $all('Stato override non recente: sincronizza l’agent.');
    if(empty($state['remote_enabled']))return $all('Abilita il consenso override remoto in Setup OBS dell’agent.');
    if(!$plan||$plan['ack_revision']===null||(int)$plan['ack_revision']!==(int)$plan['revision']||!$plan['synced_at']||strtotime($plan['synced_at'].' UTC')<$now-20)
        return $all('Palinsesto non ancora confermato dall’agent.');
    if($event['canceled']||!empty($event['archived_at']))return $all('Evento annullato o rimosso.');
    if($active&&!$own)return $all('La regia è riservata a un altro evento o revisione.');
    if($queued)return $all('Una richiesta è già in attesa di conferma.');
    $retryCode=$own&&!empty($event['retry_only'])&&$active['mode']!=='fault'?'busy':scheduleRetryReason($event,$phases,$job,$now,!empty($plan['enabled']));
    $retry=version_compare($agentVersion,'0.12.3','<')?'Aggiorna l’agent alla 0.12.3':($retryCode==='accepted'?'':(['disabled'=>'Abilita automazione AUTO sull’agent','expired'=>'Recupero consentito dalla preparazione fino a tre minuti prima dello stop','busy'=>'Tentativo già in corso','not_owned'=>'Avvio già riuscito, incerto oppure annullato manualmente','not_allowed'=>'Nessun errore recuperabile o broadcast non pronto'][$retryCode]??'Recupero non disponibile'));
    $blocked=static fn(string $reason)=>array_replace($all($reason),['retry_now'=>$retry]);
    if($own&&$active['mode']==='fault')return $blocked('Override in errore: verifica OBS dalla macchina.');
    if(isset($phases['stop'])||isset($phases['close']))return $blocked('Evento con esiti definitivi: verifica recupero o riprogramma.');
    $live=($phases['start']['outcome']??null)==='ok';
    $unstarted=!isset($phases['start'])&&(!isset($phases['prepare'])||$phases['prepare']['outcome']==='ok');
    if(!$live&&!$unstarted)return $blocked('Fasi precedenti non riuscite: verifica OBS e usa Recupera e avvia.');
    if(!$own&&!empty($event['retry_only']))return $blocked('Tentativo non autorizzato localmente: usa Recupera e avvia.');
    if(!$live&&!$own&&(int)$event['stop_at']<=$now)return $all('Evento scaduto: usa Riprogramma.');
    $early=(int)$event['prepare_at']>$now+7200;
    $inPlan=(int)$event['prepare_at']<=$now+30*86400;
    $youtubeReady=!$job||($job['status']==='ready'&&!in_array($job['remote_status']??'', ['complete','revoked','missing'],true));
    $start='';
    if($live)$start='Streaming già avviato';
    elseif(!$inPlan)$start='Evento oltre i 30 giorni sincronizzati';
    elseif(!$youtubeReady)$start='Broadcast YouTube non pronto o concluso';
    elseif(empty($plan['enabled']))$start='Abilita automazione AUTO sull’agent';
    elseif($early&&version_compare($agentVersion,'0.12.1','<'))$start='Aggiorna l’agent alla 0.12.1 per anticipare più di due ore';
    $hold=$live?'Streaming già avviato':(!$youtubeReady?'Broadcast YouTube non pronto':($early?'Sospensione disponibile nelle 2 ore prima della preparazione':''));
    $resume=!$own?'Nessun override da ripristinare':(!$live&&!$youtubeReady?'Broadcast YouTube non pronto':(!$live&&(int)$event['prepare_at']<=$now&&empty($plan['enabled'])?'Abilita automazione AUTO sull’agent':''));
    return ['hold'=>$hold,'start_now'=>$start,'stop_now'=>$live?'':'Streaming non avviato dallo scheduler','extend'=>!$live?'Streaming non avviato dallo scheduler':(!$youtubeReady?'Broadcast YouTube non pronto o concluso':''),'resume'=>$resume,'retry_now'=>$retry];
}
function overrideContext(array $event,int $now): array {
    $agent=$event['agent_id'];$id=$event['id'];
    $event=scheduleRetryContext($event);
    $s=overrideState($agent);
    $plan=q('SELECT * FROM sc_schedule_state WHERE agent_id=?',[$agent])->fetch()?:null;
    $version=(string)q('SELECT agent_version FROM sc_agents WHERE id=?',[$agent])->fetchColumn();
    $phases=array_column(q('SELECT * FROM sc_schedule_results WHERE event_id=? AND revision=?',[$id,$event['revision']])->fetchAll(),null,'phase');
    $job=ytJob($id);$queued=(bool)q("SELECT id FROM sc_override_commands WHERE agent_id=? AND status='queued' AND expires_at>?",[$agent,$now])->fetchColumn();
    return overrideAvailability($event,$s,$phases,$job,$plan,$queued,$version,$now);
}
function overrideQueue(array $event,array $actor,string $token,string $action,int $minutes,int $now): string {
    $agent=$event['agent_id'];$id=$event['id'];
    $s=overrideState($agent);
    if(!$s||!$s['remote_enabled']||strtotime($s['synced_at'].' UTC')<$now-20||$s['token']!==$token)throw new DomainException('Regia non sincronizzata, consenso remoto assente o stato cambiato. Aggiorna.');
    $active=overrideDecode($s['current_json']);
    if($active&&($active['event_id']!==$id||$active['revision']!==(int)$event['revision']))throw new DomainException('Override già attivo su un altro evento o revisione.');
    if($event['canceled']||!overrideActionValid($action,$minutes))throw new DomainException('Azione non valida.');
    $availability=overrideContext($event,$now);
    if($availability[$action]!=='')throw new DomainException($availability[$action]);
    $job=ytJob($id);
    // Check an overlapping *other machine* using the same linked YouTube stream.
    // Local scheduling also refuses overlapping ownership on the same agent.
    if($job&&in_array($action,['start_now','extend','resume'],true)){
        $template=ytTemplate($job['template_id']);
        if($template){
            $origin=q("SELECT observed_at FROM sc_schedule_results WHERE event_id=? AND revision=? AND phase='start' AND outcome='ok'",[$id,$event['revision']])->fetchColumn();
            $duration=(int)$event['stop_at']-(int)$event['stream_at'];
            $shifted=$origin!==false&&(!empty($active['shifted'])||(int)$origin<(int)$event['prepare_at']-7200);
            $base=$shifted?(int)$origin+$duration:(int)$event['stop_at'];
            $until=max($base,$now);
            if($action==='start_now')$until=(int)$event['prepare_at']>$now+7200?$now+$duration+180:$until+max(0,$now-(int)$event['stream_at'])+180;
            if($action==='resume'&&!$shifted)$until+=max(0,$now-(int)$event['stream_at'])+180;
            if($action==='extend')$until=$minutes===0?4102444800:max($now,(int)(($active['until']??0)?:$base))+$minutes*60;
            $until=min(4102444800,$until+max(60,(int)$event['close_at']-(int)$event['stop_at']));
            $others=q("SELECT e.id,e.prepare_at,e.close_at,os.current_json FROM sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id JOIN sc_schedule_events e ON e.id=j.event_id LEFT JOIN sc_override_state os ON os.agent_id=e.agent_id WHERE t.channel_id=? AND t.stream_id=? AND e.agent_id<>? AND e.id<>? AND e.canceled=0 AND ((e.prepare_at<? AND e.close_at>?) OR os.current_json IS NOT NULL)",
                [$template['channel_id'],$template['stream_id'],$agent,$id,$until+60,$now-60])->fetchAll();
            foreach($others as $other){
                $otherOverride=overrideDecode($other['current_json']);
                if(((int)$other['prepare_at']<$until+60&&(int)$other['close_at']>$now-60)||($otherOverride&&$otherOverride['event_id']===$other['id']))
                    throw new DomainException('Possibile conflitto con la stessa chiave YouTube su un’altra regia. Verifica prima il palinsesto.');
            }
        }
    }
    overrideExpire($agent,$now);
    if(q("SELECT id FROM sc_override_commands WHERE agent_id=? AND status='queued' LIMIT 1",[$agent])->fetchColumn())throw new DomainException('Una richiesta è già in attesa di conferma.');
    $cmd=randomToken(16);
    q("INSERT INTO sc_override_commands(id,agent_id,event_id,revision,expected_token,action,minutes,expires_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
        [$cmd,$agent,$id,(int)$event['revision'],$token,$action,$minutes,$now+60]);
    audit('user:'.$actor['id'],'override.request.'.$action,$id);
    return $cmd;
}
