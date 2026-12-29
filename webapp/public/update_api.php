<?php
declare(strict_types=1);
define('SC_API',true);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/updates.php';
header('Content-Type: application/json; charset=utf-8');
function updateReply(int $status,array $body): never {http_response_code($status);echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit;}
if($_SERVER['REQUEST_METHOD']!=='POST'){header('Allow: POST');updateReply(405,['error'=>'method']);}
if(!preg_match('~^application/json(?:\s*;|$)~i',(string)($_SERVER['CONTENT_TYPE']??'')))updateReply(415,['error'=>'json_required']);
$raw=file_get_contents('php://input',false,null,0,8193);
if($raw===false||strlen($raw)>8192)updateReply(413,['error'=>'size']);
$b=json_decode($raw,true,8);if(!is_array($b))updateReply(400,['error'=>'json']);
$id=$b['agent_id']??null;$token=$_SERVER['HTTP_X_STREAMCONTROL_TOKEN']??'';
if(!updHex($id,32)||!updHex($token,64)||!q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL',[$id,tokenHash($token)])->fetchColumn())updateReply(401,['error'=>'unauthorized']);
$v=$b['version']??null;$mode=$b['mode']??null;$fp=$b['fingerprint']??null;$ready=$b['ready']??null;$reason=$b['reason']??null;$claim=$b['claim']??null;$receipt=$b['receipt']??null;
if(!updVersion($v)||!is_string($mode)||!isset(UPDATE_MODES[$mode])||($fp!==null&&!updHex($fp,64))||!is_bool($ready)||!is_string($reason)||!isset(UPDATE_REASONS[$reason])||$ready!==($reason==='ready')||
   ($claim!==null&&!updHex($claim,32)))updateReply(400,['error'=>'invalid_status']);
if($receipt!==null&&(!is_array($receipt)||!updHex($receipt['id']??null,32)||($receipt['agent_id']??null)!==$id||
   !in_array($receipt['outcome']??null,['success','failed','rolled_back'],true)||!in_array($receipt['code']??null,UPDATE_CODES,true)))updateReply(400,['error'=>'invalid_receipt']);
ensureAccountsSchema();ensureObsSchema();ensureScheduleSchema();ensureUpdateSchema();
$now=time();$db->beginTransaction();
try{
    accountLock();
    $c=q('SELECT * FROM sc_update_catalog WHERE id=1 FOR UPDATE')->fetch();$m=updCurrent($c);
    $agent=q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL FOR UPDATE',[$id,tokenHash($token)])->fetchColumn();
    if(!$agent){$db->rollBack();updateReply(401,['error'=>'unauthorized']);}
    updExpire($now);
    q("INSERT INTO sc_update_agents(agent_id,version,mode,fingerprint,ready,reason,seen_at) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE version=VALUES(version),mode=VALUES(mode),fingerprint=VALUES(fingerprint),ready=VALUES(ready),reason=VALUES(reason),seen_at=VALUES(seen_at)",
      [$id,$v,$mode,$fp,(int)$ready,$reason,$now]);
    $ack=null;
    if($receipt){
        $j=q('SELECT * FROM sc_update_jobs WHERE id=? AND agent_id=?',[$receipt['id'],$id])->fetch();
        if($j){
            if(in_array($j['state'],['installing','unknown'],true)){
                $out=$receipt['outcome'];$code=$receipt['code'];
                if($out==='success'&&($v!==$j['version']||$code!=='verified')){$out='failed';$code='changed';}
                q('UPDATE sc_update_jobs SET state=?,result_code=?,finished_at=? WHERE id=?',[$out,$code,$now,$j['id']]);
                audit('agent:'.$id,'update.'.$out,$j['id']);
            }
            $ack=$j['id'];
        }
    }
    $j=updPending($id);$eligible=$m&&$fp!==null&&$fp===$c['fingerprint']&&in_array($mode,['manual','auto'],true)&&updNewer($m['version'],$v);
    if($j&&$j['state']==='queued'&&(!$eligible||$j['manifest_hash']!==$m['hash']||!updActorValid($j)||($j['actor_id']===null&&$mode!=='auto'))){
        q("UPDATE sc_update_jobs SET state='canceled',result_code='changed',finished_at=? WHERE id=?",[$now,$j['id']]);$j=false;
    }
    if(!$j&&$eligible&&$mode==='auto'&&$ready&&$claim===null&&
       !q('SELECT id FROM sc_update_jobs WHERE agent_id=? AND manifest_hash=? LIMIT 1',[$id,$m['hash']])->fetchColumn()){
        updQueue($id,$m,null,$now);$j=updPending($id);
    }
    $approved=false;$offer=null;$serverReason=null;
    if($j&&$j['state']==='queued'&&$eligible&&$ready){
        $serverReason=updServerReadiness($id,$now);
        if($claim===null&&$serverReason==='ready')$offer=$j['id'];
        elseif($claim===$j['id']&&$serverReason==='ready'){
            q("UPDATE sc_update_jobs SET state='installing',claimed_at=? WHERE id=? AND state='queued'",[$now,$j['id']]);
            q("UPDATE sc_obs_status SET state='busy',recording=0,safe_to_close=0,updated_at=UTC_TIMESTAMP() WHERE agent_id=?",[$id]);
            audit('agent:'.$id,'update.claimed',$j['id']);$approved=true;$offer=$j['id'];
        }
    }
    $db->commit();
    updateReply(200,['agent_id'=>$id,'envelope'=>$m['envelope']??null,'job_id'=>$offer,'approved'=>$approved,'receipt_ack'=>$ack,'server_at'=>$now,'server_reason'=>$serverReason]);
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
