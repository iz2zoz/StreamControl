<?php
// SOLO test locale CI. Non incluso nel pacchetto webapp. Non usare in produzione.
if (getenv('SC_TEST_MODE') !== '1' || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || php_sapi_name() !== 'cli-server') {
    http_response_code(403); exit;
}
if (($_SERVER['HTTP_X_SC_TEST_TLS'] ?? '') === 'yes') $_SERVER['HTTPS']='on';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
$allowed = ['/index.php','/setup.php','/api.php','/install.php','/users.php','/account.php','/enroll.php','/recover.php','/obs.php','/pairings.php','/system_setup.php','/switcher.php','/switcher_api.php','/multiview.php','/multiview_data.php','/palinsesto.php','/schedule_api.php','/youtube.php','/youtube_catalogs.php','/youtube_callback.php','/youtube_worker.php','/youtube_thumbnail.php','/youtube_chat.php','/override.php','/alerts.php','/alerts_setup.php','/alerts_worker.php','/updates.php','/update_api.php','/navigation_status.php','/reports.php','/backup.php'];
if (in_array($path, $allowed, true)) {
    require __DIR__ . '/../webapp/public' . $path;
    return true;
}
return false;
