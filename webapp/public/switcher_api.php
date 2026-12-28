<?php
declare(strict_types=1);
define('SC_API',true);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/multiview.php';
requireAccountsSchema();
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');exit;}
$action=field('action');
sessionInit($action!=='status');$user=requireUser();csrf();session_write_close();
header('Content-Type: application/json; charset=utf-8');
function switchReply(int $status,array $body): never {
    http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;
}
$id=field('agent');
if(!preg_match('/^[0-9a-f]{32}$/D',$id))switchReply(400,['error'=>'Regia non valida.']);
if($action!=='status'&&!canManageRegies($user))switchReply(403,['error'=>'Accesso in consultazione.']);
ensureObsSchema();
$agent=q('SELECT label,agent_version,revoked_at FROM sc_agents WHERE id=?',[$id])->fetch();
if(!$agent||$agent['revoked_at']!==null)switchReply(404,['error'=>'Regia non disponibile.']);
if($action==='status'){
    // A selected regia has a short independent lease: do not activate all the other encoders.
    q("INSERT INTO sc_obs_switch_watch(agent_id,viewed_until) VALUES(?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 16 SECOND))
       ON DUPLICATE KEY UPDATE viewed_until=VALUES(viewed_until)",[$id]);
    q("UPDATE sc_multiview_frames SET payload=NULL,updated_at=NULL WHERE agent_id=? AND updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 16 SECOND)",[$id]);
    $s=q('SELECT * FROM sc_obs_status WHERE agent_id=?',[$id])->fetch()?:null;
    $fresh=obsFresh($s);
    $row=q('SELECT * FROM sc_obs_details WHERE agent_id=?',[$id])->fetch()?:null;
    $d=$fresh?obsDecodeDetails($row):null;
    // Live switching uses a stricter age than ordinary encoder commands.
    $recent=$row&&strtotime($row['updated_at'].' UTC')>=time()-15;
    $sw=$recent?($d['switcher']??null):null;
    $pending=obsPending($id);
    $state=$fresh?$s['state']:'unknown';
    $online=in_array($state,['ready','streaming'],true);
    $allowed=canManageRegies($user)&&$online&&$recent&&$s['remote_enabled']&&!empty($d['switch_enabled'])&&$sw&&$sw['stable']&&!$pending;
    $frameRow=q('SELECT enabled,payload,updated_at FROM sc_multiview_frames WHERE agent_id=?',[$id])->fetch()?:null;
    $frame=null;
    if($fresh&&in_array($state,['ready','streaming','reconnecting'],true)&&!empty($frameRow['enabled'])&&
       !empty($frameRow['payload'])&&strtotime($frameRow['updated_at'].' UTC')>=time()-12)
        $frame=json_decode($frameRow['payload'],true);
    // Latest command status is keyed by ID; never treat an enqueue as success.
    $last=q("SELECT c.id,c.action,c.outcome,c.dispatched_at,c.expires_at,c.result_code,t.target_name
        FROM sc_obs_commands c LEFT JOIN sc_obs_command_targets t ON t.command_id=c.id
        WHERE c.agent_id=? ORDER BY c.created_at DESC,c.id DESC LIMIT 1",[$id])->fetch();
    $watch=field('watch');
    if(preg_match('/^[0-9a-f]{32}$/D',$watch)){
        $tracked=q("SELECT c.id,c.action,c.outcome,c.dispatched_at,c.expires_at,c.result_code,t.target_name
          FROM sc_obs_commands c LEFT JOIN sc_obs_command_targets t ON t.command_id=c.id WHERE c.agent_id=? AND c.id=?",[$id,$watch])->fetch();
        if($tracked)$last=$tracked;
    }
    $status=!$fresh?'Stato OBS non aggiornato':(OBS_STATES[$state]??'Sconosciuto');
    if(!canManageRegies($user))$reason='Accesso in consultazione.';
    elseif($pending)$reason='Comando in attesa di esito.';
    elseif(!$online)$reason='OBS non disponibile per lo switching.';
    elseif(!$sw)$reason='Catalogo scene non disponibile: aggiorna l’agent e abilita lo switching remoto.';
    elseif(empty($d['switch_enabled']))$reason='Switching sospeso localmente (consenso o fase del palinsesto).';
    elseif(!$sw['stable'])$reason='Transizione in corso. Attendi.';
    elseif(!$s['remote_enabled'])$reason='Controllo remoto disabilitato.';
    else $reason='Pronto per lo switching.';
    $outputs=[];
    foreach(['start_stream','stop_stream','start_record','stop_record'] as $output)
        $outputs[$output]=(bool)(canManageRegies($user)&&$fresh&&$recent&&!$pending&&($d['output_control']??null)===true&&obsAllowed($s,$output,$d));
    switchReply(200,['outputs'=>$outputs,'recording'=>$fresh&&in_array($state,['ready','streaming','reconnecting','closed'],true)?(bool)$s['recording']:null,
      'audio'=>$sw&&$online?($d['audio']??null):null,'audio_allowed'=>(bool)($allowed&&!empty($d['audio_enabled'])),
      'source_allowed'=>(bool)($allowed&&!empty($d['source_enabled'])),'label'=>$agent['label'],'state'=>$state,'status'=>$status,'switcher'=>$sw,
      'allowed'=>(bool)$allowed,'reason'=>$reason,'pending'=>$pending?['id'=>$pending['id'],'action'=>OBS_ACTIONS[$pending['action']]??$pending['action'],'cancelable'=>(obsSwitchAction($pending['action'])||obsOutputAction($pending['action']))&&$pending['dispatched_at']===null]:null,
      'last'=>$last?['id'=>$last['id'],'action'=>OBS_ACTIONS[$last['action']]??$last['action'],'target'=>$last['target_name'],
        'status'=>obsCommandLabel($last),'outcome'=>$last['outcome'],'result'=>OBS_RESULTS[$last['result_code']??'']??null]:null,
      'frame'=>$frame,'frame_updated'=>$frame?localDate($frameRow['updated_at']):null,
      'frame_enabled'=>(bool)($frameRow['enabled']??false),'updated'=>$sw?localDate($row['updated_at']):null]);
}
if(!obsSwitchAction($action)&&!obsOutputAction($action)&&$action!=='cancel_command')switchReply(400,['error'=>'Comando sconosciuto.']);
$db->beginTransaction();
try{
    accountLock();$actor=lockActor($user);
    if(!canManageRegies($actor))throw new DomainException('Operazione non autorizzata.');
    $locked=q('SELECT revoked_at FROM sc_agents WHERE id=? FOR UPDATE',[$id])->fetch();
    if(!$locked||$locked['revoked_at']!==null)throw new DomainException('Regia revocata.');
    if($action==='cancel_command'){
        $command=field('command_id');
        if(!preg_match('/^[0-9a-f]{32}$/D',$command))throw new DomainException('Comando non valido.');
        $n=q("UPDATE sc_obs_commands SET outcome='canceled',result_code='canceled',finished_at=UTC_TIMESTAMP()
             WHERE id=? AND agent_id=? AND action IN ('set_preview','set_program','take','set_transition','show_source','hide_source','mute_input','unmute_input','set_input_volume','start_stream','stop_stream','start_record','stop_record') AND dispatched_at IS NULL AND outcome IS NULL AND expires_at>UTC_TIMESTAMP()",[$command,$id])->rowCount();
        if(!$n)throw new DomainException('Comando già inviato, scaduto o annullato.');
        audit('user:'.$user['id'],'obs.canceled',$command);
    }else{
        $target=obsSwitchAction($action)?field('target'):null;$raw=field('context');
        $context=obsSwitchAction($action)&&strlen($raw)<=4096?obsSwitchContext(json_decode($raw,true,8)):null;
        $rawItem=field('source_item');$item=obsSourceAction($action)&&strlen($rawItem)<=2048?obsSceneItem(json_decode($rawItem,true,8)):null;
        $rawAudio=field('audio_command');$audio=obsAudioAction($action)&&strlen($rawAudio)<=2048?obsAudioCommand(json_decode($rawAudio,true,8)):null;
        if(!obsAudioAction($action)&&$rawAudio!=='')throw new DomainException('Parametri audio non previsti.');
        if(obsOutputAction($action)&&(field('target')!==''||$raw!==''||$rawItem!==''))throw new DomainException('Parametri non validi.');
        if(!obsSourceAction($action)&&$rawItem!=='')throw new DomainException('Parametri sorgente non previsti.');
        $s=q('SELECT * FROM sc_obs_status WHERE agent_id=?',[$id])->fetch()?:null;
        $r=q('SELECT * FROM sc_obs_details WHERE agent_id=?',[$id])->fetch()?:null;$d=obsDecodeDetails($r);
        if(!$s||!obsFresh($s)||!$r||strtotime($r['updated_at'].' UTC')<time()-15||(obsOutputAction($action)&&($d['output_control']??null)!==true)||!obsAllowed($s,$action,$d,$target,$context,$item,$audio))
            throw new DomainException('Stato o scena cambiati, comando non disponibile. Attendi il prossimo aggiornamento.');
        if(obsPending($id))throw new DomainException('È già presente un comando in attesa di esito.');
        if(!rate('obs-switch:'.$user['id'],120))throw new DomainException('Troppi comandi. Riprova più tardi.');
        $command=randomToken(16);
        q("INSERT INTO sc_obs_commands(id,agent_id,action,actor_id,actor_version,created_at,expires_at)
           VALUES(?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 15 SECOND))",[$command,$id,$action,$user['id'],$user['auth_version']]);
        if($target!==null)q('INSERT INTO sc_obs_command_targets(command_id,target_name) VALUES(?,?)',[$command,$target]);
        if($context!==null){
            $contextPayload=obsAudioAction($action)?['context'=>$context,'audio'=>$audio]:(obsSourceAction($action)?['context'=>$context,'item'=>$item]:$context);
            q('INSERT INTO sc_obs_switch_context(command_id,payload) VALUES(?,?)',[$command,json_encode($contextPayload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
        }
        audit('user:'.$user['id'],'obs.queued',$command);
    }
    $db->commit();switchReply(200,['id'=>$command,'message'=>$action==='cancel_command'?'Comando annullato.':'Comando in coda, attendi conferma OBS.']);
}catch(DomainException $ex){if($db->inTransaction())$db->rollBack();switchReply(409,['error'=>$ex->getMessage()]);}
catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
