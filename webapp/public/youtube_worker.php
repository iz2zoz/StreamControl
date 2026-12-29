<?php
declare(strict_types=1);
define('SC_API',true);
$isCli=PHP_SAPI==='cli';
if($isCli){$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='POST';}
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/alerts.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/updates.php';
require dirname(__DIR__).'/private/reports.php';
require dirname(__DIR__).'/private/maintenance.php';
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
// The alert pass is independent of YouTube (including installations with no OAuth).
// Preserve the original HTTP authorization and YouTube response field.
$reply=[];$status=200;
try{ensureYoutubeSchema();$reply['message']=ytRun();}
catch(DomainException $e){$status=409;$reply['error']=$e->getMessage();}
catch(Throwable $e){$status=500;$reply['error']='youtube_error';error_log('StreamControl YouTube worker: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
try{$reply['alerts']=alRun(true);}
catch(DomainException $e){if($status===200)$status=409;$reply['alerts_error']=$e->getMessage();}
catch(Throwable $e){if($status===200)$status=500;$reply['alerts_error']='monitor_error';$reply['alerts_diagnostic']=alDiagnostic($e,'cron');}
try{updRefreshCron();}catch(Throwable $e){error_log('StreamControl update catalog: '.get_class($e));}
try{$reply['reports']=reportMaintenance();}catch(Throwable $e){reportFailure($e);$reply['reports_error']='report_error';}
try{ensureMaintenanceSchema();$reply['audit_cleaned']=auditCleanup(time());}catch(Throwable $e){error_log('StreamControl maintenance: '.get_class($e));$reply['maintenance_error']='cleanup_error';}
http_response_code($status);echo json_encode($reply,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
