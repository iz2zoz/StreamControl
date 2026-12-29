<?php
declare(strict_types=1);
define('SC_API', true);
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/multiview.php';
require dirname(__DIR__).'/private/reports.php';
header('Content-Type: application/json; charset=utf-8');
function reply(int $status, array $body): never {
    http_response_code($status); echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); reply(405,['error'=>'method_not_allowed']); }
if (!preg_match('~^application/json(?:\s*;|$)~i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) reply(415,['error'=>'json_required']);
$action = $_GET['action'] ?? '';
$maxBody=$action==='heartbeat'?65536:($action==='multiview'?180224:4096);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $maxBody) reply(413,['error'=>'payload_too_large']);
$raw = file_get_contents('php://input', false, null, 0, $maxBody+1);
if ($raw === false || strlen($raw) > $maxBody) reply(413,['error'=>'payload_too_large']);
try { $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); } catch (JsonException $ex) { reply(400,['error'=>'invalid_json']); }
if (!is_array($body) || array_is_list($body)) reply(400,['error'=>'invalid_json']);
function param(array $body, string $key, int $max): string {
    $value = $body[$key] ?? null;
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max || !preg_match('//u',$value) || preg_match('/[\x00-\x1f\x7f]/',$value))
        reply(400,['error'=>'invalid_' . $key]);
    return trim($value);
}
if ($action === 'pair') {
    if (!rate('pair-ip:' . ip(),30)) reply(429,['error'=>'rate_limited']);
    $code = param($body,'pairing_code',64);
    if (!preg_match('/^[0-9a-f]{64}$/D',$code)) reply(400,['error'=>'invalid_pairing_code']);
    $hostname = param($body,'hostname',100); $version = param($body,'agent_version',40);
    $db->beginTransaction();
    try {
        $p = q('SELECT id,label FROM sc_pairings WHERE code_hash=? AND consumed_at IS NULL AND canceled_at IS NULL AND expires_at>UTC_TIMESTAMP() FOR UPDATE', [tokenHash($code)])->fetch();
        if (!$p) { $db->rollBack(); reply(401,['error'=>'invalid_or_expired_pairing']); }
        $id = randomToken(16); $token = randomToken();
        q('INSERT INTO sc_agents(id,label,hostname,agent_version,token_hash,created_at,last_seen) VALUES(?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
            [$id,$p['label'],$hostname,$version,tokenHash($token)]);
        q('UPDATE sc_pairings SET consumed_at=UTC_TIMESTAMP() WHERE id=?', [$p['id']]);
        audit('agent:' . $id, 'agent.paired', (string)$p['id']);
        $db->commit();
        reply(201,['agent_id'=>$id,'label'=>$p['label'],'token'=>$token,'heartbeat_seconds'=>30,'server_utc'=>gmdate('Y-m-d\TH:i:s\Z')]);
    } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
}
if ($action === 'multiview') {
    $token=$_SERVER['HTTP_X_STREAMCONTROL_TOKEN']??'';
    $id=param($body,'agent_id',32);
    if(!is_string($token)||!preg_match('/^[0-9a-f]{64}$/D',$token)||!preg_match('/^[0-9a-f]{32}$/D',$id))reply(401,['error'=>'unauthorized']);
    if(!q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL',[$id,tokenHash($token)])->fetchColumn())reply(401,['error'=>'unauthorized_or_revoked']);
    ensureObsSchema();
    $frame=multiviewNormalize($body['frame']??null);
    if($frame===null)reply(400,['error'=>'invalid_frame']);
    $db->beginTransaction();
    try{
        $a=q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL FOR UPDATE',[$id,tokenHash($token)])->fetchColumn();
        if(!$a){$db->rollBack();reply(401,['error'=>'unauthorized_or_revoked']);}
        $enabled=(bool)q('SELECT enabled FROM sc_multiview_frames WHERE agent_id=?',[$id])->fetchColumn();
        $active=$enabled&&multiviewWatching($id);
        if($active)q('UPDATE sc_multiview_frames SET payload=?,updated_at=UTC_TIMESTAMP() WHERE agent_id=? AND enabled=1',
            [json_encode($frame,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$id]);
        else q('UPDATE sc_multiview_frames SET payload=NULL,updated_at=NULL WHERE agent_id=?',[$id]);
        $db->commit();reply(200,['active'=>$active]);
    }catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
}
if ($action === 'heartbeat') {
    $token = $_SERVER['HTTP_X_STREAMCONTROL_TOKEN'] ?? '';
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/D',$token)) reply(401,['error'=>'unauthorized']);
    $id = param($body,'agent_id',32);
    if (!preg_match('/^[0-9a-f]{32}$/D',$id)) reply(400,['error'=>'invalid_agent_id']);
    $hostname = param($body,'hostname',100); $version = param($body,'agent_version',40);
    $hasObs=array_key_exists('obs',$body);
    $cache=catalogNormalize($body['obs_catalog']??[]);
    $multiviewEnabled=$body['multiview_enabled']??false;
    if($cache===null||!is_bool($multiviewEnabled))reply(400,['error'=>'invalid_catalog_or_multiview']);
    $snapshot=$body['obs']??null;$result=$body['obs_result']??null;
    $rawDetails=$body['obs_details']??null;$details=$rawDetails===null?null:obsDetailsNormalize($rawDetails);
    if($rawDetails!==null&&(!$hasObs||$details===null))reply(400,['error'=>'invalid_obs_details']);
    if($hasObs && !obsSnapshotValid($snapshot))reply(400,['error'=>'invalid_obs_status']);
    if($result!==null && (!$hasObs || !is_array($result) || !is_string($result['id']??null)
       || !preg_match('/^[0-9a-f]{32}$/D',$result['id']) || !in_array($result['outcome']??null,['success','rejected','uncertain'],true)
       || !is_string($result['result_code']??null) || !isset(OBS_RESULTS[$result['result_code']])))
       reply(400,['error'=>'invalid_obs_result']);
    if($hasObs) {
        // Authenticate before doing schema work; recheck while holding the row lock.
        if(!q('SELECT id FROM sc_agents WHERE id=? AND token_hash=? AND revoked_at IS NULL',[$id,tokenHash($token)])->fetchColumn())reply(401,['error'=>'unauthorized_or_revoked']);
        ensureAccountsSchema();ensureObsSchema();
    }
    $db->beginTransaction();
    try {
        if($hasObs)accountLock();
        $a = q('SELECT label,revoked_at FROM sc_agents WHERE id=? AND token_hash=? FOR UPDATE', [$id,tokenHash($token)])->fetch();
        if (!$a || $a['revoked_at'] !== null) { $db->rollBack(); reply(401,['error'=>'unauthorized_or_revoked']); }
        q('UPDATE sc_agents SET last_seen=UTC_TIMESTAMP(),hostname=?,agent_version=? WHERE id=?', [$hostname,$version,$id]);
        $reportAt=time();
        $command=$hasObs?obsHeartbeat($id,$snapshot,$result,$details):null;
        $watching=false;
        if($hasObs){
            catalogHeartbeat($id,$snapshot,$details,$cache);
            $watching=multiviewHeartbeat($id,$multiviewEnabled,$snapshot['state']);
        }
        $db->commit();
        // Keep reporting failures isolated from the successful control heartbeat.
        if($hasObs){try{
            // Bound waiting for ancillary report locks; the primary command transaction is already committed.
            $db->exec('SET SESSION innodb_lock_wait_timeout=1');$db->exec('SET SESSION lock_wait_timeout=2');
            reportObserve($id,$snapshot['state'],$details,$reportAt);
        }catch(Throwable $historyError){reportFailure($historyError);}}
        $response=['agent_id'=>$id,'label'=>$a['label'],'heartbeat_seconds'=>$hasObs&&($snapshot['remote_enabled']||$details!==null||$multiviewEnabled)?10:30,'server_utc'=>gmdate('Y-m-d\TH:i:s\Z')];
        // Faster command polling only while the live panel/multiview is watched and
        // a new agent has explicitly enabled live switching.
        if($hasObs&&!empty($details['switch_enabled'])&&multiviewWatching($id))$response['heartbeat_seconds']=3;
        if($hasObs)$response['audio_active']=(bool)q('SELECT agent_id FROM sc_obs_switch_watch WHERE agent_id=? AND viewed_until>UTC_TIMESTAMP()',[$id])->fetchColumn();
        if($hasObs){$response['multiview_active']=$watching;$response['obs_protocol']=1;$response['obs_details_version']=1;$response['obs_command']=$command;if($result!==null)$response['obs_result_ack']=$result['id'];}
        reply(200,$response);
    } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
}
reply(404,['error'=>'unknown_action']);
