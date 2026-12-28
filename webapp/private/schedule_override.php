<?php
declare(strict_types=1);
const OVERRIDE_MODES=['hold'=>'Avvio sospeso','start'=>'Avvio manuale','rearm'=>'Ripresa automazione','extend'=>'Prolungamento','stop'=>'Stop manuale','fault'=>'Verifica necessaria'];
const OVERRIDE_ACTIONS=['hold'=>'Sospendi avvio','start_now'=>'Avvia ora','stop_now'=>'Termina ora','extend'=>'Prolunga','resume'=>'Ripristina automazione'];
const OVERRIDE_CODES=['accepted'=>'Acquisito dalla macchina','disabled'=>'Consenso non disponibile','expired'=>'Richiesta scaduta','changed'=>'Contesto cambiato','busy'=>'Regia occupata','conflict'=>'Altra diretta riservata','not_allowed'=>'Condizioni di sicurezza','not_owned'=>'Evento/stream non riconosciuto'];
function overrideActionValid($action,$minutes): bool {
    return is_string($action)&&isset(OVERRIDE_ACTIONS[$action])&&is_int($minutes)&&($action==='extend'?($minutes>=0&&$minutes<=720):$minutes===0);
}
function overrideCurrent($v): ?array {
    if(!is_array($v)||!scheduleId($v['event_id']??null)||!is_int($v['revision']??null)||$v['revision']<1||$v['revision']>2147483647||
        !is_string($v['mode']??null)||!isset(OVERRIDE_MODES[$v['mode']])||!is_int($v['at']??null)||$v['at']<946684800||$v['at']>4102444800||
        !is_int($v['until']??null)||$v['until']<0||$v['until']>4102444800)return null;
    return array_intersect_key($v,array_flip(['event_id','revision','mode','at','until']));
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
function overrideQueue(array $event,array $actor,string $token,string $action,int $minutes,int $now): string {
    $agent=$event['agent_id'];$id=$event['id'];
    $s=overrideState($agent);
    if(!$s||!$s['remote_enabled']||strtotime($s['synced_at'].' UTC')<$now-20||$s['token']!==$token)throw new DomainException('Regia non sincronizzata, consenso remoto assente o stato cambiato. Aggiorna.');
    $active=overrideDecode($s['current_json']);
    if($active&&($active['event_id']!==$id||$active['revision']!==(int)$event['revision']))throw new DomainException('Override già attivo su un altro evento o revisione.');
    if($event['canceled']||!overrideActionValid($action,$minutes))throw new DomainException('Azione non valida.');
    if(!$active&&((int)$event['prepare_at']>$now+7200||(int)$event['close_at']<$now-86400))throw new DomainException('Evento fuori dalla finestra di intervento.');
    $job=ytJob($id);
    if($job&&in_array($action,['start_now','hold','resume','extend'],true)&&($job['status']!=='ready'||($action==='start_now'&&in_array($job['remote_status']??'', ['complete','revoked'],true))))throw new DomainException('Broadcast YouTube non pronto o già concluso.');
    // Check an overlapping *other machine* using the same linked YouTube stream.
    // Local scheduling also refuses overlapping ownership on the same agent.
    if($job&&in_array($action,['start_now','extend','resume'],true)){
        $template=ytTemplate($job['template_id']);
        if($template){
            $until=max((int)$event['stop_at'],$now);
            if($action==='start_now'||$action==='resume')$until+=max(0,$now-(int)$event['stream_at'])+180;
            if($action==='extend')$until=$minutes===0?4102444800:max($until,(int)($active['until']??0))+$minutes*60;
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
