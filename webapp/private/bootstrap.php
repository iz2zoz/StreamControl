<?php
declare(strict_types=1);
require_once __DIR__ . '/security.php';
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('UTC');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if (!isset($_SERVER['HTTPS']) || !in_array(strtolower((string)$_SERVER['HTTPS']), ['on','1'], true)) {
    http_response_code(403); exit('StreamControl richiede HTTPS. Aprire l’indirizzo HTTPS configurato.');
}
header('Strict-Transport-Security: max-age=31536000');
set_exception_handler(static function(Throwable $ex): void {
    // Non registrare richieste, password, payload o messaggi PDO potenzialmente sensibili.
    error_log('StreamControl: ' . get_class($ex) . ' at ' . basename($ex->getFile()) . ':' . $ex->getLine());
    http_response_code(500);
    if (defined('SC_API')) { header('Content-Type: application/json'); echo '{"error":"server_error"}'; }
    else { echo 'Errore interno. Verificare configurazione e log PHP.'; }
});
if (PHP_VERSION_ID < 80200 || PHP_INT_SIZE < 8 || !extension_loaded('pdo_mysql') || !extension_loaded('openssl')) {
    http_response_code(503); exit('Richiesti PHP 8.2+ a 64 bit, PDO MySQL e OpenSSL.');
}
if (!is_file(__DIR__ . '/config.php')) { http_response_code(503); exit('Configurazione mancante. Consultare la guida di installazione.'); }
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
$db = new PDO('mysql:host=' . $cfg['db_host'] . ';port=' . (int)$cfg['db_port'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4',
    $cfg['db_user'], $cfg['db_password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
$db->exec("SET time_zone = '+00:00'");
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
function sessionInit(bool $touch = true): void {
    global $cfg;
    ini_set('session.use_strict_mode','1'); ini_set('session.use_only_cookies','1');
    ini_set('session.use_trans_sid','0'); ini_set('session.gc_maxlifetime','28800');
    session_name('streamcontrol_session');
    $path = rtrim((string)(parse_url($cfg['base_url'], PHP_URL_PATH) ?? ''), '/') . '/';
    session_set_cookie_params(['lifetime'=>0,'path'=>$path,'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    session_start();
    if (isset($_SESSION['uid']) && (time() - (int)($_SESSION['seen'] ?? 0) > 1800 || time() - (int)($_SESSION['login'] ?? 0) > 28800)) {
        $_SESSION = []; session_regenerate_id(true);
    }
    if ($touch && isset($_SESSION['uid'])) $_SESSION['seen'] = time();
    $_SESSION['csrf'] ??= randomToken();
}
function csrf(): void {
    $actual = $_POST['csrf'] ?? '';
    if (!is_string($actual) || !hash_equals($_SESSION['csrf'], $actual)) { http_response_code(403); exit('Richiesta non valida. Ricaricare la pagina.'); }
}
function field(string $name): string { $v = $_POST[$name] ?? ''; return is_string($v) ? $v : ''; }
function csrfField(): string { return '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf']) . '">'; }
function redirect(string $to = 'index.php'): never { header('Location: ' . $to, true, 303); exit; }
function localDate(?string $s): string {
    global $cfg;
    return $s === null ? '—' : (new DateTimeImmutable($s, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($cfg['timezone']))->format('d/m/Y H:i:s');
}
