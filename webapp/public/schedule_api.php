<?php
declare(strict_types=1);
define('SC_API',true);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
header('Content-Type: application/json; charset=utf-8');
function scheduleReply(int $status,array $body): never {http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST'){header('Allow: POST');scheduleReply(405,['error'=>'method_not_allowed']);}
if(!preg_match('~^application/json(?:\s*;|$)~i',(string)($_SERVER['CONTENT_TYPE']??'')))scheduleReply(415,['error'=>'json_required']);
$raw=file_get_contents('php://input',false,null,0,65537);
if($raw===false||strlen($raw)>65536)scheduleReply(413,['error'=>'payload_too_large']);
try{$body=json_decode($raw,true,8,JSON_THROW_ON_ERROR);}catch(JsonException){scheduleReply(400,['error'=>'invalid_json']);}
if(!is_array($body))scheduleReply(400,['error'=>'invalid_json']);
$id=$body['agent_id']??null;$token=$_SERVER['HTTP_X_STREAMCONTROL_TOKEN']??'';
if(!scheduleId($id)||!is_string($token)||!preg_match('/^[0-9a-f]{64}$/D',$token))scheduleReply(401,['error'=>'unauthorized']);
if(!q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL',[$id,tokenHash($token)])->fetchColumn())scheduleReply(401,['error'=>'unauthorized']);
$revision=$body['revision']??null;$day=$body['day']??0;$enabled=$body['enabled']??null;$results=$body['results']??[];
if(!is_int($revision)||$revision< -1||$revision>2147483647||!is_int($day)||$day<0||!is_bool($enabled)||!is_array($results)||!array_is_list($results)||count($results)>96)
    scheduleReply(400,['error'=>'invalid_sync']);
$override=null;
if(array_key_exists('override_status',$body)){
    $override=overrideNormalize($body['override_status']);
    if($override===null)scheduleReply(400,['error'=>'invalid_override']);
}
$retryProtocol=($body['retry_protocol']??null)===1;
$retry=$body['retry']??null;
if($retry!==null&&(!$retryProtocol||!is_array($retry)||!scheduleId($retry['id']??null)||!scheduleId($retry['event_id']??null)||
    !is_int($retry['revision']??null)||$retry['revision']<1||$retry['revision']>=2147483647))scheduleReply(400,['error'=>'invalid_retry']);
$clean=[];
foreach($results as $r){$v=scheduleResultNormalize($r);if(!$v)scheduleReply(400,['error'=>'invalid_result']);$clean[]=$v;}
ensureYoutubeSchema();
$locked=false;
if($retry!==null){try{ytLock();$locked=true;}catch(DomainException){scheduleReply(409,['error'=>'busy']);}}
$db->beginTransaction();
try{
    if(!q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL FOR UPDATE',[$id,tokenHash($token)])->fetchColumn()){
        $db->rollBack();scheduleReply(401,['error'=>'unauthorized']);
    }
    q('INSERT IGNORE INTO sc_schedule_state(agent_id) VALUES(?)',[$id]);
    $state=q('SELECT revision FROM sc_schedule_state WHERE agent_id=?',[$id])->fetch();$rev=(int)$state['revision'];
    $now=time();$today=intdiv($now,86400);$baseRev=$rev;
    $ack=[];$consumed=false;
    foreach($clean as $r){
        $event=q('SELECT revision,stream_at FROM sc_schedule_events WHERE id=? AND agent_id=?',[$r['event_id'],$id])->fetch();
        // Ignore foreign or unknown IDs. A result is accepted only for an existing revision of this agent.
        if(!$event||$r['revision']>(int)$event['revision'])continue;
        $insert=q('INSERT IGNORE INTO sc_schedule_results(event_id,revision,phase,outcome,code,observed_at,received_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP())',
         [$r['event_id'],$r['revision'],$r['phase'],$r['outcome'],$r['code'],$r['at']]);
        // An early execution/skip consumes this occurrence. Future fresh
        // caches must not start it again at the original scheduled time.
        if($insert->rowCount()&&$r['revision']===(int)$event['revision']&&$r['phase']==='start'&&$r['at']<(int)$event['stream_at'])$consumed=true;
        $ack[]=scheduleResultKey($r);
    }
    if($consumed){scheduleBump($id);$rev++;}
    $grant=null;$retryCode=null;
    if($retry!==null){
        $attempt=$revision===$baseRev&&$day===$today?scheduleRetryGrant($id,$retry,$now,$enabled,$override):['code'=>'changed'];
        $retryCode=$attempt['code'];$grant=$attempt['grant']??null;
        if($grant!==null)$rev++;
    }
    $events=null;$pending=null;
    if($rev!==$revision||$today!==$day){
        $rows=q("SELECT e.*,j.status AS yt_status,ar.archived_at,rr.request_id IS NOT NULL AS retry_only,EXISTS(SELECT 1 FROM sc_schedule_results sr WHERE sr.event_id=e.id AND sr.revision=e.revision AND sr.phase='start' AND sr.observed_at<e.stream_at) AS consumed FROM sc_schedule_events e LEFT JOIN sc_yt_jobs j ON j.event_id=e.id LEFT JOIN sc_schedule_archive ar ON ar.event_id=e.id LEFT JOIN sc_schedule_retries rr ON rr.event_id=e.id AND rr.revision=e.revision WHERE e.agent_id=? AND e.close_at>=? AND e.prepare_at<=? ORDER BY e.prepare_at,e.id LIMIT 1001",[$id,$now-2*86400,$now+30*86400])->fetchAll();
        if(count($rows)>1000){$db->rollBack();scheduleReply(409,['error'=>'snapshot_too_large']);}
        $events=[];$pending=[];
        foreach($rows as $r){
            if($r['yt_status']===null||$r['yt_status']==='ready'||$r['canceled']||$r['consumed'])$events[]=scheduleWire($r,$retryProtocol);
            else $pending[]=scheduleWire($r,true);
        }
    }
    q('UPDATE sc_schedule_state SET ack_revision=?,synced_at=UTC_TIMESTAMP(),enabled=? WHERE agent_id=?',
        [$revision>=0&&$revision<=$rev?$revision:null,(int)$enabled,$id]);
    $command=null;
    if($override!==null){
        try{$command=overrideSync($id,$override,$now,$rev===$revision&&$today===$day);}
        catch(DomainException){$db->rollBack();scheduleReply(400,['error'=>'invalid_override_scope']);}
    }
    $db->commit();
    if($locked){ytUnlock();$locked=false;}
    scheduleReply(200,['agent_id'=>$id,'revision'=>$rev,'day'=>$today,'server_at'=>$now,'lease_until'=>$now+86400,'events'=>$events,'pending_events'=>$pending,'accepted'=>$ack,'override_command'=>$command,'retry_grant'=>$grant,'retry_code'=>$retryCode]);
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}finally{if($locked)ytUnlock();}
