<?php
declare(strict_types=1);
require_once __DIR__ . '/http.php';
if (!is_file(__DIR__ . '/config.php')) {
    if (!defined('SC_API') && $_SERVER['REQUEST_METHOD'] === 'GET') redirect('install.php');
    http_response_code(503); exit('Configurazione mancante. Consultare la guida di installazione.');
}
$cfg = require __DIR__ . '/config.php';
if (!is_array($cfg) || !preg_match('/^[0-9a-f]{64}$/D', (string)($cfg['app_key'] ?? ''))
    || (strtolower((string)($cfg['app_key'] ?? '')) === str_repeat('0',64))
    || !preg_match('~^https://[^/?#@\s]+(?:/[^?#\s]*)?$~D', (string)($cfg['base_url'] ?? ''))
    || !filter_var($cfg['base_url'], FILTER_VALIDATE_URL)) {
    http_response_code(503); exit('Configurazione non valida. Consultare la guida.');
}
if (!empty($cfg['setup_enabled']) && (!preg_match('/^[0-9a-f]{64}$/D', (string)($cfg['setup_key'] ?? '')) || hash_equals($cfg['app_key'], $cfg['setup_key']) || $cfg['setup_key'] === str_repeat('0',64))) {
    http_response_code(503); exit('Chiave di setup non valida.');
}
$key = hex2bin($cfg['app_key']);
$db = connectDatabase($cfg);
function q(string $sql, array $params = []): PDOStatement { global $db; $s = $db->prepare($sql); $s->execute($params); return $s; }
function audit(string $actor, string $action, string $subject = ''): void {
    q('INSERT INTO sc_audit(actor,action,subject,created_at) VALUES(?,?,?,UTC_TIMESTAMP())', [$actor, $action, $subject]);
}
function rate(string $scope, int $limit = 10): bool {
    $bucket = intdiv(time(), 600); $hash = hash('sha256', $scope);
    if (random_int(1,100) === 1) q('DELETE FROM sc_rate WHERE bucket<? LIMIT 1000', [$bucket-144]);
    q('INSERT INTO sc_rate(scope_hash,bucket,attempts) VALUES(?,?,1) ON DUPLICATE KEY UPDATE attempts=LEAST(attempts+1,1000000)', [$hash, $bucket]);
    return (int)q('SELECT attempts FROM sc_rate WHERE scope_hash=? AND bucket=?', [$hash,$bucket])->fetchColumn() <= $limit;
}
function ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'); }
function localDate(?string $s): string {
    global $cfg;
    return $s === null ? '—' : (new DateTimeImmutable($s, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($cfg['timezone']))->format('d/m/Y H:i:s');
}
