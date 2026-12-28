<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
requireAccountsSchema();sessionInit();$user=requireUser();
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');exit('Metodo non consentito.');}
csrf();if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
ensureYoutubeSchema();
$id=field('id');$return=field('return')==='schedule'?'schedule':'youtube';$locked=false;$event=null;$error='';$notice='';
try{
    if(!scheduleId($id))throw new DomainException('Evento non valido.');
    ytLock();$locked=true;$db->beginTransaction();accountLock();$actor=lockActor($user);
    if(!canManageRegies($actor))throw new DomainException('Operazione non autorizzata.');
    $event=q('SELECT e.id,e.agent_id,e.start_at,e.canceled,j.status,j.chat_enabled,j.broadcast_id,t.made_for_kids FROM sc_schedule_events e JOIN sc_yt_jobs j ON j.event_id=e.id JOIN sc_yt_templates t ON t.id=j.template_id WHERE e.id=? FOR UPDATE',[$id])->fetch();
    if(!$event||$event['canceled']||$event['status']==='deleted')throw new DomainException('Evento non disponibile.');
    $old=$event['chat_enabled']===null?'unset':(string)$event['chat_enabled'];
    if(field('expected_chat')!==$old)throw new DomainException('Preferenza cambiata. Ricarica.');
    $action=field('action');
    if($action==='preference'){
        $choice=ytChatChoice(field('chat'));ytChatValidate($choice,$event);
        if($old!==(string)$choice)q('UPDATE sc_yt_jobs SET chat_enabled=?,chat_confirmed_at=NULL WHERE event_id=?',[$choice,$id]);
        $notice='Preferenza chat salvata. Lo stato su YouTube e lo scheduler non sono stati modificati.';
    }elseif($action==='confirm'||$action==='clear'){
        if($old!=='0'||!ytId($event['broadcast_id'],64)||field('video')!==$event['broadcast_id'])throw new DomainException('Diretta o preferenza cambiata. Ricarica.');
        if($action==='confirm'){
            q('UPDATE sc_yt_jobs SET chat_confirmed_at=UTC_TIMESTAMP() WHERE event_id=?',[$id]);
            $notice='Conferma manuale registrata. Non è una verifica delle API.';
        }else{
            q('UPDATE sc_yt_jobs SET chat_confirmed_at=NULL WHERE event_id=?',[$id]);
            $notice='Avviso chat riaperto.';
        }
    }else throw new DomainException('Azione non valida.');
    // No status, schedule revision, updated_at, or API mutations.
    audit('user:'.$actor['id'],'youtube.chat_'.$action,$id);$db->commit();
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=ytMessage($e);}
finally{if($locked)ytUnlock();}
if($return==='schedule'&&$event){
    $_SESSION['schedule_notice']=$notice;$_SESSION['schedule_error']=$error;
    redirect('palinsesto.php?regia='.$event['agent_id'].'&from='.scheduleDate((int)$event['start_at'],'Y-m-d').'#event-'.$id);
}
$_SESSION['yt_error']=$error;$_SESSION['yt_notice']=$notice;
redirect('youtube.php'.(scheduleId($id)?'#chat-'.$id:''));
