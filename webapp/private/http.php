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
function sessionInit(bool $touch = true): void {
    global $cfg;
    ini_set('session.use_strict_mode','1'); ini_set('session.use_only_cookies','1');
    ini_set('session.use_trans_sid','0'); ini_set('session.gc_maxlifetime','28800');
    session_name('streamcontrol_session');
    $path = isset($cfg['base_url']) ? rtrim((string)(parse_url($cfg['base_url'], PHP_URL_PATH) ?? ''), '/') . '/' : installCookiePath();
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
function installCookiePath(): string {
    $path = str_replace('\\','/',dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/install.php')));
    return rtrim($path,'/') . '/';
}
function connectDatabase(array $cfg): PDO {
    $db = new PDO('mysql:host=' . $cfg['db_host'] . ';port=' . (int)$cfg['db_port'] . ';dbname=' . $cfg['db_name'] . ';charset=utf8mb4',
        $cfg['db_user'], $cfg['db_password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    $db->exec("SET time_zone = '+00:00'");
    return $db;
}
