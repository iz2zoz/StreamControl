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
