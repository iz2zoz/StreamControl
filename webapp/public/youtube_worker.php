<?php
declare(strict_types=1);
define('SC_API',true);
$isCli=PHP_SAPI==='cli';
if($isCli){$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';}
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
header('Content-Type: application/json; charset=utf-8');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit('{"error":"method"}');}
if(!$isCli){
    $token=$_SERVER['HTTP_X_STREAMCONTROL_CRON']??'';
    if(!is_string($token)||!preg_match('/^[0-9a-f]{64}$/D',$token)){http_response_code(401);exit('{"error":"unauthorized"}');}
    // Avoid unauthenticated migrations.
    if(!(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_yt_settings'")->fetchColumn()){http_response_code(401);exit('{"error":"unauthorized"}');}
    $s=ytSettings();
    if(!$s||!is_string($s['cron_hash'])||!hash_equals($s['cron_hash'],tokenHash($token))){http_response_code(401);exit('{"error":"unauthorized"}');}
}
ensureYoutubeSchema();
try{echo json_encode(['message'=>ytRun()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
