<?php
declare(strict_types=1);
define('SC_API',true);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/navigation.php';
header('Content-Type: application/json; charset=utf-8');
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);header('Allow: GET');echo '{"error":"method"}';exit;}
// Read-only and authenticated. In particular polling must not keep an idle
// operator logged in past the ordinary inactivity/session deadlines.
sessionInit(false);
$user=currentUser();
session_write_close();
if(!$user){http_response_code(401);echo '{"error":"authentication_required"}';exit;}
echo json_encode(['open'=>navAlertCount()],JSON_THROW_ON_ERROR);
