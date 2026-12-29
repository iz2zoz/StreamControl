<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/security.php';
require __DIR__.'/../webapp/private/reports.php';
function reportCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
$t=1800000000;
$r=reportInitial(str_repeat('a',32),'streaming',$t,$t-30);
$r=reportAdvance($r,'streaming',['stream_kbps'=>4000,'congestion_pct'=>0,'stream_frames'=>1000,'stream_skipped'=>10],$t,$t-30);
$r=reportAdvance($r,'streaming',['stream_kbps'=>999999],$t+3,$t-30);
reportCheck($r['samples']===1&&$r['last_seen']===$t+3&&reportMean($r,'bitrate')===4000.0,'fast polling does not bias average');
$r=reportAdvance($r,'reconnecting',['stream_kbps'=>9999,'congestion_pct'=>50,'stream_frames'=>1500,'stream_skipped'=>20],$t+30,null);
$r=reportAdvance($r,'reconnecting',null,$t+36,null);
$r=reportAdvance($r,'streaming',['stream_kbps'=>6000,'congestion_pct'=>10,'stream_frames'=>2000,'stream_skipped'=>22],$t+60,$t-30);
reportCheck($r['samples']===3&&$r['reconnects']===1&&$r['bitrate_n']===2&&reportMean($r,'bitrate')===5000.0&&reportMean($r,'congestion')===20.0,'valid samples, no bitrate on reconnect, single reconnect episode');
reportCheck($r['skipped_delta']===12&&$r['frames_delta']===1000&&$r['counter_n']===2,'paired counters counted once');
$r=reportAdvance($r,'streaming',['stream_frames'=>2,'stream_skipped'=>1],$t+90,$t-30);
reportCheck($r['skipped_delta']===12&&$r['frames_delta']===1000,'counter reset never introduces negative or fictitious frames');
$r=reportAdvance($r,'streaming',null,$t+120,$t-30);
$r=reportAdvance($r,'streaming',['stream_kbps'=>0,'stream_frames'=>50,'stream_skipped'=>3],$t+150,$t-30);
reportCheck($r['counter_n']===2&&$r['bitrate_n']===3&&$r['bitrate_min']===0.0,'missing counters not bridged; genuine zero bitrate counted');
reportCheck(reportEndReason($r,'busy',null,$t+151)===null,'busy not considered stop');
reportCheck(reportEndReason($r,'ready',null,$t+160)==='observed_stop','idle OBS after active stream');
reportCheck(reportEndReason($r,'closed',null,$t+241)==='lost_contact','late idle does not assert stop time');
reportCheck(reportEndReason($r,'streaming',$t+155,$t+160)==='restart','stream duration reset splits session');
reportCheck(reportOrigin('streaming',['stream_seconds'=>5],$t)===$t-5&&reportOrigin('reconnecting',['stream_seconds'=>5],$t)===null,'origin derived only from streaming duration');
reportCheck(reportCsvText(' =2+2')==="' =2+2"&&reportCsvText('@SUM(A1)')==="'@SUM(A1)"&&reportCsvText('Messa; 9:00')==='Messa; 9:00','CSV formula injection guard');
reportCheck(reportVideoUrl('Fixture1234')!==null&&reportVideoUrl('javascript:alert(1)')===null,'watch link allowlist');
$zone=new DateTimeZone('Europe/Rome');
[$a,$b,$start,$end]=reportRange('2026-03-29','2026-03-29',$zone,$t);
reportCheck($end-$start===23*3600,'local date range handles DST spring day');
[$a,$b,$start,$end]=reportRange('2026-10-25','2026-10-25',$zone,$t);
reportCheck($end-$start===25*3600,'local date range handles DST autumn day');
try{reportRange('2024-01-01','2026-12-29',$zone,$t);throw new RuntimeException('Range accepted');}catch(DomainException){echo "PASS: bounded filter range\n";}
