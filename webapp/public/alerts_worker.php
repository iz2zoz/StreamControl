<?php
declare(strict_types=1);
// Optional independent watchdog. Same credential as the existing HTTPS
// worker, but no YouTube calls and no update of the monitored cron timestamp.
define('SC_API',true);
$isCli=PHP_SAPI==='cli';
if($isCli){$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';}
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/alerts.php';
header('Content-Type: application/json; charset=utf-8');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');exit('{"error":"method"}');}
if(!$isCli){
    $token=$_SERVER['HTTP_X_STREAMCONTROL_CRON']??'';
    if(!is_string($token)||!preg_match('/^[0-9a-f]{64}$/D',$token)){http_response_code(401);exit('{"error":"unauthorized"}');}
    if(!(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_yt_settings'")->fetchColumn()){http_response_code(401);exit('{"error":"unauthorized"}');}
    $s=ytSettings();
    if(!$s||!is_string($s['cron_hash'])||!hash_equals($s['cron_hash'],tokenHash($token))){http_response_code(401);exit('{"error":"unauthorized"}');}
}
try{$r=alRun(false);$late=alCronLate(alSettings(),time());if($late)http_response_code(503);echo json_encode(['alerts'=>$r,'cron_late'=>$late],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
catch(DomainException $e){http_response_code(409);echo json_encode(['error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);}
catch(Throwable $e){http_response_code(500);echo json_encode(['error'=>'monitor_error','diagnostic'=>alDiagnostic($e,'watchdog')],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);}
