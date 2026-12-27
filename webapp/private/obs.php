<?php
declare(strict_types=1);

const OBS_ACTIONS=['open'=>'Apri OBS','close'=>'Chiudi OBS','start_stream'=>'Avvia streaming','stop_stream'=>'Termina streaming'];
const OBS_STATES=['unconfigured'=>'Non configurato','closed'=>'Chiuso','ready'=>'Pronto','streaming'=>'In streaming','reconnecting'=>'Riconnessione','unreachable'=>'Aperto / WebSocket non raggiungibile','blocked'=>'Controllo non disponibile','busy'=>'Operazione in corso'];
const OBS_OUTCOMES=['success'=>'Completato','rejected'=>'Rifiutato','uncertain'=>'Esito da verificare','canceled'=>'Annullato'];
const OBS_RESULTS=['verified'=>'Stato richiesto verificato','already'=>'Stato già raggiunto','not_allowed'=>'Condizioni di sicurezza non soddisfatte','connection'=>'OBS WebSocket non disponibile','timeout'=>'Tempo scaduto; verifica OBS','error'=>'Errore locale, verifica OBS','disabled'=>'Controllo remoto disattivato','changed'=>'Stato o autorizzazioni cambiati','canceled'=>'Annullato prima dell’invio'];
function ensureObsSchema(): void {
    global $db;
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_obs_status','sc_obs_commands')")->fetchColumn();
    if($n===2)return;
    foreach(explode(';',(string)file_get_contents(__DIR__.'/obs_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
}
function obsSnapshotValid($v): bool {
    return is_array($v) && is_string($v['state']??null) && isset(OBS_STATES[$v['state']])
        && is_bool($v['recording']??null) && is_bool($v['safe_to_close']??null) && is_bool($v['remote_enabled']??null)
        && (!$v['recording'] || in_array($v['state'],['ready','streaming','reconnecting'],true))
        && (!$v['safe_to_close'] || ($v['state']==='ready'&&!$v['recording']));
}
function obsFresh(?array $s): bool {
    return $s!==null && !empty($s['updated_at']) && strtotime($s['updated_at'].' UTC')>=time()-35;
}
function obsAllowed(array $s,string $action): bool {
    if(empty($s['remote_enabled']))return false;
    return match($action) {
        'open'=>$s['state']==='closed',
        'close'=>$s['state']==='ready'&&(bool)$s['safe_to_close']&&!(bool)$s['recording'],
        'start_stream'=>$s['state']==='ready',
        'stop_stream'=>in_array($s['state'],['streaming','reconnecting'],true),
        default=>false
    };
}
function obsPending(string $agent): array|false {
    return q("SELECT * FROM sc_obs_commands WHERE agent_id=? AND outcome IS NULL AND
       ((dispatched_at IS NULL AND expires_at>UTC_TIMESTAMP()) OR
        (dispatched_at IS NOT NULL AND dispatched_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 120 SECOND)))
        ORDER BY created_at DESC LIMIT 1",[$agent])->fetch();
}
function obsCommandLabel(array $c): string {
    if($c['outcome']!==null)return OBS_OUTCOMES[$c['outcome']]??'Esito sconosciuto';
    if($c['dispatched_at']!==null)return strtotime($c['dispatched_at'].' UTC')<time()-120?'Esito non ricevuto':'Inviato all’agent';
    return strtotime($c['expires_at'].' UTC')<=time()?'Scaduto senza invio':'In attesa';
}
// Called inside heartbeat transaction while the agent row is locked.
function obsHeartbeat(string $id,array $snapshot,?array $result): ?array {
    if($result!==null){
        $n=q("UPDATE sc_obs_commands SET outcome=?,result_code=?,finished_at=UTC_TIMESTAMP()
             WHERE id=? AND agent_id=? AND dispatched_at IS NOT NULL AND outcome IS NULL",
             [$result['outcome'],$result['result_code'],$result['id'],$id])->rowCount();
        if($n)audit('agent:'.$id,'obs.'.$result['outcome'],$result['id']);
    }
    q("INSERT INTO sc_obs_status(agent_id,state,recording,safe_to_close,remote_enabled,updated_at)
       VALUES(?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE state=VALUES(state),recording=VALUES(recording),
       safe_to_close=VALUES(safe_to_close),remote_enabled=VALUES(remote_enabled),updated_at=VALUES(updated_at)",
       [$id,$snapshot['state'],(int)$snapshot['recording'],(int)$snapshot['safe_to_close'],(int)$snapshot['remote_enabled']]);
    // Never deliver an accepted command twice. No fallback to a later retry after a timeout.
    $c=q("SELECT * FROM sc_obs_commands WHERE agent_id=? AND dispatched_at IS NULL AND outcome IS NULL
          AND expires_at>UTC_TIMESTAMP() ORDER BY created_at,id LIMIT 1 FOR UPDATE",[$id])->fetch();
    if(!$c)return null;
    $actor=q('SELECT role,enabled,reset_required,auth_version FROM sc_users WHERE id=?',[$c['actor_id']])->fetch();
    if(!$actor || !$actor['enabled'] || $actor['reset_required'] || !in_array($actor['role'],['admin','operator'],true)
         || (string)$actor['auth_version']!==(string)$c['actor_version'] || !obsAllowed($snapshot,$c['action'])){
        q("UPDATE sc_obs_commands SET outcome='canceled',result_code='changed',finished_at=UTC_TIMESTAMP() WHERE id=?",[$c['id']]);
        audit('agent:'.$id,'obs.canceled',$c['id']);return null;
    }
    q("UPDATE sc_obs_commands SET dispatched_at=UTC_TIMESTAMP() WHERE id=?",[$c['id']]);
    audit('agent:'.$id,'obs.dispatched',$c['id']);
    return ['id'=>$c['id'],'action'=>$c['action']];
}
