<?php
declare(strict_types=1);
define('SC_API',true);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/multiview.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/youtube_template_catalog.php';
requireAccountsSchema();
header('Content-Type: application/json; charset=utf-8');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');exit;}
sessionInit();$user=currentUser();
if(!$user){http_response_code(401);echo '{"error":"session_expired"}';exit;}
csrf();
if(!canManageRegies($user)){http_response_code(403);echo '{"error":"forbidden"}';exit;}
session_write_close();
ensureObsSchema();ensureYoutubeSchema();
try{
    echo json_encode(ytModelCatalog(field('channel'),field('agent')),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}catch(DomainException $e){
    http_response_code(400);echo json_encode(['error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
