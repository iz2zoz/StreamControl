<?php
declare(strict_types=1);
define('SC_API', true);
require dirname(__DIR__) . '/private/bootstrap.php';
header('Content-Type: application/json; charset=utf-8');
function reply(int $status, array $body): never {
    http_response_code($status); echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR); exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Allow: POST'); reply(405,['error'=>'method_not_allowed']); }
if (!preg_match('~^application/json(?:\s*;|$)~i', (string)($_SERVER['CONTENT_TYPE'] ?? ''))) reply(415,['error'=>'json_required']);
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 4096) reply(413,['error'=>'payload_too_large']);
$raw = file_get_contents('php://input', false, null, 0, 4097);
if ($raw === false || strlen($raw) > 4096) reply(413,['error'=>'payload_too_large']);
try { $body = json_decode($raw, true, 8, JSON_THROW_ON_ERROR); } catch (JsonException $ex) { reply(400,['error'=>'invalid_json']); }
if (!is_array($body) || array_is_list($body)) reply(400,['error'=>'invalid_json']);
function param(array $body, string $key, int $max): string {
    $value = $body[$key] ?? null;
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max || !preg_match('//u',$value) || preg_match('/[\x00-\x1f\x7f]/',$value))
        reply(400,['error'=>'invalid_' . $key]);
    return trim($value);
}
$action = $_GET['action'] ?? '';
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
if ($action === 'heartbeat') {
    $token = $_SERVER['HTTP_X_STREAMCONTROL_TOKEN'] ?? '';
    if (!is_string($token) || !preg_match('/^[0-9a-f]{64}$/D',$token)) reply(401,['error'=>'unauthorized']);
    $id = param($body,'agent_id',32);
    if (!preg_match('/^[0-9a-f]{32}$/D',$id)) reply(400,['error'=>'invalid_agent_id']);
    $hostname = param($body,'hostname',100); $version = param($body,'agent_version',40);
    $db->beginTransaction();
    try {
        $a = q('SELECT label,revoked_at FROM sc_agents WHERE id=? AND token_hash=? FOR UPDATE', [$id,tokenHash($token)])->fetch();
        if (!$a || $a['revoked_at'] !== null) { $db->rollBack(); reply(401,['error'=>'unauthorized_or_revoked']); }
        q('UPDATE sc_agents SET last_seen=UTC_TIMESTAMP(),hostname=?,agent_version=? WHERE id=?', [$hostname,$version,$id]);
        $db->commit();
        reply(200,['agent_id'=>$id,'label'=>$a['label'],'heartbeat_seconds'=>30,'server_utc'=>gmdate('Y-m-d\TH:i:s\Z')]);
    } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
}
reply(404,['error'=>'unknown_action']);
