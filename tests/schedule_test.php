<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/schedule.php';
function checkSchedule(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
$rome=new DateTimeZone('Europe/Rome');
$utc=scheduleLocalInstant('2027-01-05T18:00',$rome);
checkSchedule(gmdate('H:i',$utc)==='17:00','Rome winter to UTC');
foreach(['2027-03-28T02:30','2027-10-31T02:30'] as $date){
  try{scheduleLocalInstant($date,$rome);throw new RuntimeException('Accepted DST gap/fold');}catch(DomainException){}
}
echo "PASS: DST gap and fold rejected\n";
$daily=scheduleOccurrences('2027-03-27T18:00','daily','2027-03-29',$rome);
checkSchedule(count($daily)===3&&$daily[1]-$daily[0]===23*3600,'recurrence keeps local time across DST');
$monthly=scheduleOccurrences('2027-01-31T12:00','monthly','2027-04-30',$rome);
checkSchedule(count($monthly)===2,'monthly skips nonexistent month day');
$a=scheduleTimes($utc,60,10,1,1,2);
$b=scheduleTimes($utc+3600,60,10,1,1,2);
checkSchedule(scheduleOverlap($a,$b),'technical reservation overlap');
$c=scheduleTimes($utc+7200,60,10,1,1,2);
checkSchedule(!scheduleOverlap($a,$c),'distant events non-overlap');
checkSchedule(scheduleResultNormalize(['event_id'=>str_repeat('a',32),'revision'=>1,'phase'=>'start','outcome'=>'ok','code'=>'verified','at'=>$utc])!==null,'allowed result');
checkSchedule(scheduleResultNormalize(['event_id'=>str_repeat('a',32),'revision'=>1,'phase'=>'arbitrary','outcome'=>'ok','code'=>'verified','at'=>$utc])===null,'result allowlist');
$oid=str_repeat('b',32);
$cur=['event_id'=>$oid,'revision'=>1,'mode'=>'extend','at'=>$utc,'until'=>0];
$os=['token'=>str_repeat('c',32),'remote'=>true,'current'=>$cur,'receipt'=>null];
checkSchedule(overrideNormalize($os)!==null,'override wire status');
checkSchedule(overrideNormalize(array_replace($os,['current'=>array_replace($cur,['mode'=>'arbitrary'])]))===null,'unknown override mode rejected');
checkSchedule(overrideNormalize(array_replace($os,['receipt'=>['id'=>$oid,'outcome'=>'accepted','code'=>'busy']]))===null,'inconsistent receipt rejected');
checkSchedule(overrideActionValid('extend',0)&&overrideActionValid('extend',120)&&!overrideActionValid('extend',721)&&!overrideActionValid('start_now',15),'override actions and limits');

// 0.12.1: future start only on a current, enabled plan and updated agent.
$now=$utc;$fixture=['id'=>$oid,'revision'=>1,'canceled'=>0,'prepare_at'=>$now+2*86400,'stop_at'=>$now+2*86400+3600];
$status=['synced_at'=>gmdate('Y-m-d H:i:s',$now),'remote_enabled'=>1,'current_json'=>null];
$plan=['revision'=>10,'ack_revision'=>10,'synced_at'=>$status['synced_at'],'enabled'=>1];
$allowed=overrideAvailability($fixture,$status,[],null,$plan,false,'0.12.1',$now);
checkSchedule($allowed['start_now']===''&&$allowed['hold']!=='','early start allowed, distant hold does not reserve for days');
checkSchedule(overrideAvailability($fixture,$status,[],null,$plan,false,'0.12.0',$now)['start_now']!=='','old agent protected');
checkSchedule(overrideAvailability($fixture,$status,[],['status'=>'staged'],$plan,false,'0.12.1',$now)['start_now']!=='','unarmed YouTube blocked');
checkSchedule(overrideAvailability($fixture,$status,[],null,array_replace($plan,['enabled'=>0]),false,'0.12.1',$now)['start_now']!=='','paused scheduler blocked');
checkSchedule(overrideAvailability($fixture,$status,[],null,array_replace($plan,['ack_revision'=>9]),false,'0.12.1',$now)['start_now']!=='','stale plan blocked');
checkSchedule(overrideAvailability($fixture,$status,['start'=>['outcome'=>'skipped']],null,$plan,false,'0.12.1',$now)['start_now']!=='','terminal start cannot be replayed');
checkSchedule(!schedulePast($fixture+['close_at'=>$now+100],$now)&&schedulePast($fixture+['close_at'=>$now-1],$now),'past classification');

// 0.12.3: same guarded eligibility for local grant and remote queue.
$retryFixture=array_replace($fixture,['prepare_at'=>$now-600,'stop_at'=>$now+3600]);
$failed=['prepare'=>['outcome'=>'ok'],'start'=>['outcome'=>'failed','code'=>'changed']];
checkSchedule(scheduleRetryReason($retryFixture,$failed,null,$now,true)==='accepted','failed start after OBS reopen can recover');
checkSchedule(overrideAvailability($retryFixture,$status,$failed,null,$plan,false,'0.12.3',$now)['retry_now']==='','new agent offers explicit recovery');
checkSchedule(overrideAvailability($retryFixture,$status,$failed,null,$plan,false,'0.12.2',$now)['retry_now']!=='','old agent cannot receive recovery');
checkSchedule(scheduleRetryReason($retryFixture,['start'=>['outcome'=>'uncertain']],null,$now,true)==='not_owned','uncertain start never retried');
checkSchedule(scheduleRetryReason($retryFixture,['start'=>['outcome'=>'ok']],null,$now,true)==='not_owned','successful start never retried');
checkSchedule(scheduleRetryReason($retryFixture,['start'=>['outcome'=>'skipped','code'=>'manual']],null,$now,true)==='not_owned','manual skip never overridden');
checkSchedule(scheduleRetryReason($retryFixture,$failed,['status'=>'ready','remote_status'=>'complete'],$now,true)!=='accepted','completed YouTube blocked');
checkSchedule(scheduleRetryReason($retryFixture,$failed,null,$now,false)==='disabled','paused automation blocked');
checkSchedule(scheduleRetryReason($retryFixture,$failed,null,$now+3500,true)==='expired','last three minutes blocked');
