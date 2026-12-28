<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/schedule.php';
require __DIR__.'/../webapp/private/youtube.php';
require __DIR__.'/../webapp/private/alerts.php';
function alCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
function signal(array $list,string $kind): array {return array_column($list,null,'kind')[$kind];}
$t=1800000000;
$a=['id'=>str_repeat('a',32),'label'=>'Fixture','created_epoch'=>$t-600,'last_seen_epoch'=>$t-181,
    'obs_epoch'=>$t,'obs_state'=>'streaming','details_epoch'=>$t,'details'=>['stream_kbps'=>4000,'stream_skipped_delta'=>0,'congestion_pct'=>0]];
alCheck(signal(alAgentSignals($a,$t),'agent_offline')['active']===true,'offline beyond three minutes');
alCheck(signal(alAgentSignals(array_replace($a,['last_seen_epoch'=>$t-120]),$t),'agent_offline')['active']===null,'stale telemetry cannot resolve offline incident');
alCheck(signal(alAgentSignals(array_replace($a,['last_seen_epoch'=>$t-75]),$t),'agent_offline')['active']===false,'heartbeat recovery');
alCheck(signal(alAgentSignals($a,$t),'stream_health')['active']===false,'healthy encoder');
$bad=array_replace($a,['details'=>['stream_kbps'=>3500,'stream_skipped_delta'=>2,'congestion_pct'=>0]]);
alCheck(signal(alAgentSignals($bad,$t),'stream_health')['active']===true,'encoder skipped frames alert');
alCheck(signal(alAgentSignals(array_replace($a,['obs_state'=>'reconnecting']),$t),'stream_health')['active']===true,'manual or scheduled encoder reconnecting');
alCheck(signal(alAgentSignals(array_replace($bad,['details_epoch'=>$t-36]),$t),'stream_health')['active']===null,'stale detail does not imply congestion or recovery');
alCheck(signal(alAgentSignals(array_replace($bad,['obs_state'=>'ready']),$t),'stream_health')['clear']==='ended','intentional ending is not a recovery of output quality');
$e=['id'=>str_repeat('b',32),'revision'=>1,'title'=>'Celebrazione','prepare_at'=>$t-600,'stream_at'=>$t-300,'stop_at'=>$t+1800,'yt_status'=>'queued'];
$s=alEventSignals($a,$e,null,$t);
alCheck(signal($s,'prepare_failed')['active']===true&&signal($s,'start_failed')['active']===true&&signal($s,'youtube_error')['active']===true,'missed schedule outcomes and not-ready broadcast');
$future=array_replace($e,['prepare_at'=>$t+3600,'stream_at'=>$t+4000,'stop_at'=>$t+7000,'yt_status'=>'uncertain']);
$s=alEventSignals($a,$future,null,$t);
alCheck(signal($s,'prepare_failed')['active']===null&&signal($s,'start_failed')['active']===null&&signal($s,'youtube_error')['active']===true,'early YouTube error without premature phase alarm');
$running=array_replace($e,['prepare_outcome'=>'ok','start_outcome'=>'ok','start_observed'=>$t-300,'yt_status'=>'ready']);
$stopped=array_replace($a,['obs_state'=>'ready']);
alCheck(signal(alEventSignals($stopped,$running,null,$t),'stream_interrupted')['active']===true,'confirmed scheduled stream now observed stopped');
alCheck(signal(alEventSignals(array_replace($stopped,['obs_epoch'=>$t-36]),$running,null,$t),'stream_interrupted')['active']===null,'stale observation never claims interruption');
alCheck(signal(alEventSignals($a,$running,null,$t),'stream_interrupted')['active']===false,'fresh streaming observation resolves interruption');
alCheck(signal(alEventSignals($a,array_replace($running,['yt_remote_status'=>'complete']),null,$t),'youtube_error')['active']===true,'premature remote completion despite ready job');
alCheck(signal(alEventSignals($a,array_replace($running,['yt_remote_status'=>'complete','stop_outcome'=>'ok']),null,$t),'youtube_error')['active']===false,'normal completion not flagged');
$ov=['event_id'=>$e['id'],'revision'=>1,'at'=>$t-60,'until'=>0,'mode'=>'hold'];
$s=alEventSignals($a,$e,$ov,$t);
alCheck(signal($s,'prepare_failed')['active']===false&&signal($s,'start_failed')['active']===false&&signal($s,'stream_interrupted')['clear']==='ended','hold does not generate missed start or false recovery');
$ov=array_replace($ov,['mode'=>'start','until'=>$t+2000]);
alCheck(signal(alEventSignals($a,$e,$ov,$t),'start_failed')['active']===null,'late override uses effective start and grace');
$past=array_replace($running,['stop_at'=>$t-60]);
$ov=array_replace($ov,['mode'=>'extend','until'=>0]);
alCheck(signal(alEventSignals($stopped,$past,$ov,$t),'stream_interrupted')['active']===true,'indefinite extension still expects live encoder');
$ov=array_replace($ov,['mode'=>'stop','until'=>$t-10]);
alCheck(signal(alEventSignals($stopped,$running,$ov,$t),'stream_interrupted')['clear']==='ended','manual early stop is not a fault');
alCheck(signal(alEventSignals($stopped,array_replace($running,['stop_outcome'=>'ok']),null,$t),'stream_interrupted')['active']===false,'verified scheduler stop is intentional');
alCheck(signal(alEventSignals($stopped,array_replace($running,['revision'=>2]),$ov,$t),'start_failed')['active']===false,'old retained override does not misdiagnose new revision');
alCheck(signal(alEventSignals($a,array_replace($e,['prepare_code'=>'manual','prepare_outcome'=>'skipped']),null,$t),'start_failed')['active']===false,'explicit manual handoff suppressed');
alCheck(signal(alEventSignals($a,array_replace($e,['prepare_outcome'=>'failed','prepare_code'=>'connection']),null,$t),'prepare_failed')['active']===true,'explicit preparation error');
alCheck(alKey('start_failed',$a['id'],$e['id'],1)!==alKey('start_failed',$a['id'],$e['id'],2),'per-occurrence revision fingerprints');
$rules=[''=>['agent_offline'=>['monitor'=>1,'telegram'=>1,'email'=>0]],$a['id']=>['agent_offline'=>['monitor'=>0,'telegram'=>0,'email'=>0]]];
alCheck(alRule($rules,$a['id'],'agent_offline')['monitor']===0&&alRule($rules,str_repeat('c',32),'agent_offline')['telegram']===1&&alRule([],$a['id'],'start_failed')['email']===0,'per-regia overrides and safe initial destinations');
$settings=['created_at'=>$t-1000,'last_cron'=>$t-720,'cron_minutes'=>10];
alCheck(!alCronLate($settings,$t)&&alCronLate($settings,$t+1),'cron expected frequency plus grace');
alCheck(alValidAddress('streamcontrol@example.invalid')&&!alValidAddress("a@example.invalid\r\nBcc: other@example.invalid")&&!alValidAddress('a@example.invalid,b@example.invalid'),'mail headers restricted to one safe address');
alCheck(alValidToken('123456789:'.str_repeat('a',30))&&!alValidToken('https://example.invalid')&&alValidChat('-1001234567890')&&!alValidChat('x&foo=abc'),'Telegram token and destination allowlist');

// The administrator gets a useful reference without exception messages or data.
$pdo=new PDOException('sensitive password and SELECT private_data');
$pdo->errorInfo=['42S22',1054,'sensitive column and host'];
try{alStage('signals',static fn()=>alStage('read_events',static function()use($pdo){throw $pdo;}));throw new RuntimeException('Expected scan error');}
catch(AlertScanException $e){
    alCheck($e->diagnostic==='AL-read_events · DB 42S22 / 1054'&&!str_contains($e->getMessage(),'sensitive'),'safe nested stage and SQLSTATE');
}
$bad=new AlertScanException('settings',new TypeError('secret'));
alCheck($bad->diagnostic==='AL-settings · TYPE'&&!str_contains($bad->getMessage(),'secret'),'non-DB failure reference');
try{alStage('lock',static function(){throw new DomainException('Monitoraggio già in corso.');});throw new RuntimeException('Expected domain error');}
catch(DomainException $e){alCheck($e->getMessage()==='Monitoraggio già in corso.','known concurrency message preserved');}
alCheck(alCronLate(['created_at'=>$t-1921,'last_cron'=>null,'cron_minutes'=>30],$t)&&
    !alCronLate(['created_at'=>$t-1920,'last_cron'=>null,'cron_minutes'=>30],$t),'30 minute cron and grace period');
