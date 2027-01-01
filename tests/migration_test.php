<?php
declare(strict_types=1);
// Only CI test database; no destructive DDL.
$_SERVER['HTTPS']='on'; $_SERVER['REQUEST_METHOD']='GET';
require __DIR__.'/../webapp/private/bootstrap.php';
require __DIR__.'/../webapp/private/accounts.php';
if($cfg['db_name']!=='streamcontrol_test' || getenv('SC_TEST_SETUP_MODE')!=='migration') throw new RuntimeException('Solo database CI.');
foreach(explode(';',(string)file_get_contents(__DIR__.'/../webapp/private/schema.sql')) as $sql) if(trim($sql)!=='')$db->exec($sql);
$p=makePassword('migration-fixture-2026!');$s=seal(b32encode(random_bytes(20)),$key);
q('INSERT INTO sc_users(email,password_hash,totp_secret,last_totp,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP())',['original@example.invalid',$p,$s,1234]);
$id=$db->lastInsertId();
q('INSERT INTO sc_recovery(user_id,code_hash) VALUES(?,?)',[$id,tokenHash('fixture')]);
if(!ensureAccountsSchema()||!ensureAccountsSchema())throw new RuntimeException('Migration failed.');
$row=q('SELECT * FROM sc_users WHERE id=?',[$id])->fetch();
if($row['role']!=='admin'||$row['password_hash']!==$p||$row['totp_secret']!==$s||(int)$row['last_totp']!==1234||(int)$row['auth_version']!==1)
    throw new RuntimeException('Legacy admin changed incorrectly.');
if((int)q('SELECT COUNT(*) FROM sc_recovery WHERE user_id=?',[$id])->fetchColumn()!==1)throw new RuntimeException('Recovery lost.');
echo "PASS: additive migration, original MFA/password/recovery preserved, second migration idempotent\n";

require __DIR__.'/../webapp/private/obs.php';
// Explicitly simulate 0.2.0, which had the first two tables and an existing command.
$statements=array_values(array_filter(explode(';',(string)file_get_contents(__DIR__.'/../webapp/private/obs_schema.sql')),fn($sql)=>trim($sql)!==''));
foreach(array_slice($statements,0,2) as $sql)$db->exec($sql);
$aid=randomToken(16);$cid=randomToken(16);
q('INSERT INTO sc_agents(id,label,hostname,agent_version,token_hash,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',[$aid,'fixture','fixture','0.2.0',tokenHash(randomToken())]);
q("INSERT INTO sc_obs_commands(id,agent_id,action,actor_id,actor_version,created_at,expires_at) VALUES(?,?,?,?,?,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 120 SECOND),DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 SECOND))",[$cid,$aid,'start_stream',$id,1]);
q("INSERT INTO sc_obs_status(agent_id,state,recording,safe_to_close,remote_enabled,updated_at) VALUES(?,'ready',0,1,1,UTC_TIMESTAMP())",[$aid]);
ensureObsSchema();ensureObsSchema();
if((int)q('SELECT COUNT(*) FROM sc_obs_status WHERE agent_id=?',[$aid])->fetchColumn()!==1
    ||(int)q('SELECT COUNT(*) FROM sc_obs_commands WHERE id=?',[$cid])->fetchColumn()!==1
    ||(int)q('SELECT COUNT(*) FROM sc_obs_details')->fetchColumn()!==0
    ||(int)q('SELECT COUNT(*) FROM sc_obs_command_targets')->fetchColumn()!==0
    ||(int)q('SELECT COUNT(*) FROM sc_obs_switch_context')->fetchColumn()!==0
    ||(int)q('SELECT COUNT(*) FROM sc_obs_switch_watch')->fetchColumn()!==0)
    throw new RuntimeException('Existing OBS state or history lost.');
echo "PASS: additive 0.2.0 to 0.2.1 migration preserves status and commands\n";
$snapshot=['state'=>'ready','recording'=>false,'safe_to_close'=>true,'remote_enabled'=>true];
$db->beginTransaction();
accountLock();q('SELECT id FROM sc_agents WHERE id=? FOR UPDATE',[$aid]);
if(obsHeartbeat($aid,$snapshot,null)!==null)throw new RuntimeException('Expired command delivered.');
$db->commit();
$command=q('SELECT * FROM sc_obs_commands WHERE id=?',[$cid])->fetch();
if($command['dispatched_at']!==null||obsCommandLabel($command)!=='Scaduto senza invio')throw new RuntimeException('Expired command status incorrect.');
echo "PASS: expired OBS command not delivered\n";
require __DIR__.'/../webapp/private/multiview.php';
foreach(['sc_obs_catalog','sc_multiview_watch','sc_multiview_frames'] as $table)
    if((int)q("SELECT COUNT(*) FROM $table")->fetchColumn()!==0)throw new RuntimeException('Unexpected new table data.');
q("INSERT INTO sc_obs_switch_watch(agent_id,viewed_until) VALUES(?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 16 SECOND))",[$aid]);
if(!multiviewWatching($aid)||multiviewWatching(randomToken(16))||multiviewWatching())
    throw new RuntimeException('Live panel lease not scoped to selected regia.');
q('DELETE FROM sc_obs_switch_watch WHERE agent_id=?',[$aid]);
echo "PASS: selected regia image lease isolated from other agents\n";
catalogHeartbeat($aid,$snapshot,['profiles'=>['HD'],'collections'=>['Messa']],[]);
catalogHeartbeat($aid,['state'=>'closed'],null,[]);
ensureObsSchema();
if((catalogForAgent($aid)['profiles']['names']??[])!==['HD'])throw new RuntimeException('Catalog lost during closed heartbeat/migration.');
echo "PASS: additive 0.2.2 migration and persistent offline catalog\n";

require __DIR__.'/../webapp/private/schedule.php';
ensureScheduleSchema();ensureScheduleSchema();
foreach(['sc_schedule_state','sc_schedule_events','sc_schedule_results','sc_override_state','sc_override_commands'] as $table)
    if((int)q("SELECT COUNT(*) FROM $table")->fetchColumn()!==0)throw new RuntimeException('Unexpected scheduler data.');
scheduleBump($aid);scheduleBump($aid);
if((int)q('SELECT revision FROM sc_schedule_state WHERE agent_id=?',[$aid])->fetchColumn()!==2||
   (int)q('SELECT COUNT(*) FROM sc_obs_commands WHERE id=?',[$cid])->fetchColumn()!==1)
    throw new RuntimeException('Schedule migration or revision failed.');
q('DROP TABLE sc_override_commands');q('DROP TABLE sc_override_state');
ensureScheduleSchema();ensureScheduleSchema();
if((int)q('SELECT COUNT(*) FROM sc_schedule_state WHERE agent_id=? AND revision=2',[$aid])->fetchColumn()!==1||
   (int)q('SELECT COUNT(*) FROM sc_override_state')->fetchColumn()!==0)throw new RuntimeException('Override additive migration failed');
echo "PASS: additive scheduler/override migration and per-agent revision\n";

require __DIR__.'/../webapp/private/youtube.php';
ensureYoutubeSchema();ensureYoutubeSchema();
if((int)q('SELECT COUNT(*) FROM sc_schedule_state WHERE agent_id=? AND revision=2',[$aid])->fetchColumn()!==1)throw new RuntimeException('Existing scheduler lost');
q('INSERT INTO sc_yt_settings(id,client_id,client_secret) VALUES(1,?,?)',['fixture.apps.googleusercontent.com',ytSeal('secret')]);
q('INSERT INTO sc_yt_channels(id,title,refresh_secret) VALUES(?,?,?)',['UC_fixture','Canale test',ytSeal('refresh')]);
$tid=randomToken(16);$eid=randomToken(16);
q('INSERT INTO sc_yt_templates(id,label,channel_id,agent_id,profile_name,stream_id,default_title,description,privacy,made_for_kids,dvr) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
   [$tid,'Modello','UC_fixture',$aid,'HD','stream_fixture','Messa','Descrizione','private',0,1]);
$times=scheduleTimes(time()+7200,60,10,1,1,2);
q('INSERT INTO sc_schedule_events(id,agent_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
   array_merge([$eid,$aid,'Messa','HD','Messa'],array_values($times)));
q('INSERT INTO sc_yt_jobs(event_id,template_id,updated_at) VALUES(?,?,UTC_TIMESTAMP())',[$eid,$tid]);
// Simulate the previous 0.7.0 schema with existing records before migration.
q('ALTER TABLE sc_yt_jobs DROP COLUMN chat_confirmed_at, DROP COLUMN chat_enabled');
q('ALTER TABLE sc_yt_templates DROP COLUMN chat_enabled');
ensureYoutubeSchema();ensureYoutubeSchema();
if(ytTemplate($tid)['chat_enabled']!==null||ytJob($eid)['chat_enabled']!==null||
    ytJob($eid)['chat_confirmed_at']!==null||ytJob($eid)['status']!=='queued')throw new RuntimeException('Legacy YouTube model/job altered by chat migration');
// Exercise the same creation helper used by events and series.
q('DELETE FROM sc_yt_jobs WHERE event_id=?',[$eid]);
ytCreateJob($eid,ytTemplate($tid));
if((int)ytJob($eid)['chat_enabled']!==0||!ytChatWarning(ytJob($eid)))throw new RuntimeException('Default no-chat preference not stored');
q('UPDATE sc_yt_templates SET chat_enabled=1 WHERE id=?',[$tid]);
if((int)ytJob($eid)['chat_enabled']!==0||ytChatDefault(ytTemplate($tid))!==1)throw new RuntimeException('Model change altered existing chat preference');
echo "PASS: additive YouTube chat migration, default no and immutable occurrence preference\n";
define('SC_YOUTUBE_TEST',true);
$remote=null;$insertions=0;$failInsert=false;$occupied=false;
$GLOBALS['scYoutubeTestTransport']=static function(string $url,string $method,array $headers,?string $body)use(&$remote,&$insertions,&$failInsert,&$occupied):array{
    $path=parse_url($url,PHP_URL_PATH);parse_str((string)parse_url($url,PHP_URL_QUERY),$p);
    if($path==='/token')return ['access_token'=>'mock'];
    if($path==='/youtube/v3/liveBroadcasts'){
        if($method==='POST'){
            $insertions++;if($failInsert)throw new YtHttpError(0,'transport');
            $remote=json_decode($body,true,512,JSON_THROW_ON_ERROR);
            $remote['id']='video_fixture_'.$insertions;$remote['snippet']['channelId']='UC_fixture';$remote['status']['lifeCycleStatus']='created';return $remote;
        }
        if($method==='DELETE'){$remote=null;return [];}
        if(isset($p['id']))return ['items'=>$remote?[$remote]:[]];
        if($occupied&&$p['broadcastStatus']==='upcoming')return ['items'=>[['id'=>'other','contentDetails'=>['boundStreamId'=>'stream_fixture']]]];
        return ['items'=>[]];
    }
    if($path==='/youtube/v3/liveStreams')return ['items'=>[['id'=>'stream_fixture','status'=>['streamStatus'=>'inactive'],'contentDetails'=>['isReusable'=>true]]]];
    if($path==='/youtube/v3/liveBroadcasts/bind'){
        $remote['contentDetails']['boundStreamId']=$p['streamId']??null;$remote['status']['lifeCycleStatus']='ready';return $remote;
    }
    throw new RuntimeException('Unexpected mock API call');
};
ytRun();
if(ytJob($eid)['status']!=='staged'||$insertions!==1||isset($remote['contentDetails']['boundStreamId']))throw new RuntimeException('Future broadcast not safely staged');
q('UPDATE sc_schedule_events SET prepare_at=? WHERE id=?',[time()+1800,$eid]);
q('UPDATE sc_yt_jobs SET updated_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE) WHERE event_id=?',[$eid]);
$occupied=true;ytRun();
if(ytJob($eid)['status']!=='staged'||isset($remote['contentDetails']['boundStreamId']))throw new RuntimeException('Occupied key armed');
$occupied=false;q('UPDATE sc_yt_jobs SET updated_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 2 MINUTE) WHERE event_id=?',[$eid]);ytRun();
if(ytJob($eid)['status']!=='ready'||$insertions!==1||$remote['contentDetails']['boundStreamId']!=='stream_fixture'||(int)q('SELECT revision FROM sc_schedule_state WHERE agent_id=?',[$aid])->fetchColumn()!==3)throw new RuntimeException('Broadcast not armed or schedule not bumped');
if(!ytChatWarning(ytJob($eid))||ytJob($eid)['chat_confirmed_at']!==null)throw new RuntimeException('Chat warning incorrectly cleared when arming');
echo "PASS: YouTube staging, occupied key guard, verified bind and schedule revision even with unconfirmed chat warning\n";
$other=randomToken(16);$times=scheduleTimes(time()+14400,60,10,1,1,2);
q('INSERT INTO sc_schedule_events(id,agent_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
    array_merge([$other,$aid,'Messa 2','HD','Messa'],array_values($times)));
q('INSERT INTO sc_yt_jobs(event_id,template_id,updated_at) VALUES(?,?,UTC_TIMESTAMP())',[$other,$tid]);
$failInsert=true;ytRun();ytRun();
if(ytJob($other)['status']!=='uncertain'||$insertions!==2)throw new RuntimeException('Ambiguous insert repeated');
ytQueueCancel($eid);ytRun();
if(ytJob($eid)['status']!=='deleted'||$remote!==null)throw new RuntimeException('Scheduled broadcast not deleted');
echo "PASS: ambiguous insert never repeated, managed future cancellation\n";

// Far-future one-shots are publishable immediately; a recurring occurrence is not.
$failInsert=false;
$futureIds=[];
foreach([['series',30,randomToken(16)],['singleA',90,null],['singleB',120,null]] as [$label,$days,$seriesId]){
    $futureId=randomToken(16);$futureIds[$label]=$futureId;
    $times=scheduleTimes(time()+$days*86400,60,10,1,1,2);
    q('INSERT INTO sc_schedule_events(id,agent_id,series_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
        array_merge([$futureId,$aid,$seriesId,$label,'HD','Messa'],array_values($times)));
    q('INSERT INTO sc_yt_jobs(event_id,template_id,updated_at) VALUES(?,?,UTC_TIMESTAMP())',[$futureId,$tid]);
}
$beforeRevision=(int)q('SELECT revision FROM sc_schedule_state WHERE agent_id=?',[$aid])->fetchColumn();
ytRun($futureIds['series']);
if($insertions!==2||ytJob($futureIds['series'])['status']!=='queued')throw new RuntimeException('Immediate series creation was allowed');
ytRun($futureIds['singleB']);
$created=ytJob($futureIds['singleB']);
if($created['status']!=='staged'||!$created['broadcast_id']||$insertions!==3||isset($remote['contentDetails']['boundStreamId'])||ytJob($futureIds['singleA'])['status']!=='queued')
    throw new RuntimeException('Targeted far-future one-shot not created safely');
ytRun($futureIds['singleB']);
if($insertions!==3||ytJob($futureIds['singleB'])['broadcast_id']!==$created['broadcast_id'])throw new RuntimeException('Targeted creation duplicated a broadcast');
ytRun();
if(ytJob($futureIds['singleA'])['status']!=='staged'||ytJob($futureIds['series'])['status']!=='queued'||$insertions!==4||isset($remote['contentDetails']['boundStreamId'])||
    (int)q('SELECT revision FROM sc_schedule_state WHERE agent_id=?',[$aid])->fetchColumn()!==$beforeRevision)
    throw new RuntimeException('Cron ignored one-shot or armed a far-future event');
echo "PASS: immediate one-shot links at 90/120 days, recurring horizon preserved, stable ID, no encoder authorization\n";

// 0.8.0: additive incident/outbox schema. All sends are local CLI mocks.
require __DIR__.'/../webapp/private/alerts.php';
ensureAlertsSchema();ensureAlertsSchema();
if((int)q('SELECT COUNT(*) FROM sc_schedule_state WHERE agent_id=? AND revision=?',[$aid,$beforeRevision])->fetchColumn()!==1||
    (int)q('SELECT COUNT(*) FROM sc_yt_jobs WHERE event_id=?',[$futureIds['singleB']])->fetchColumn()!==1)throw new RuntimeException('Alert migration modified previous schedules');
$clock=time();$testToken='123456789:'.str_repeat('a',30);
$cipher=seal($testToken,alKeySecret());
if($cipher===$testToken||unseal($cipher,alKeySecret())!==$testToken)throw new RuntimeException('Alert token not encrypted');
q("UPDATE sc_alert_settings SET telegram_enabled=1,telegram_secret=?,telegram_chat='-10012345',email_enabled=1,email_from='sc@example.invalid',email_to='operator@example.invalid' WHERE id=1",[$cipher]);
q("INSERT INTO sc_alert_rules(scope,kind,monitor,telegram,email) VALUES(?,'agent_offline',1,1,1)",[$aid]);
q('UPDATE sc_agents SET last_seen=FROM_UNIXTIME(?) WHERE id=?',[$clock-240,$aid]);
define('SC_ALERT_TEST',true);
$sent=[];$transportResult='sent';
$GLOBALS['scAlertTransport']=static function($channel,$message)use(&$sent,&$transportResult){$sent[]=[$channel,$message];return $transportResult;};
alRun(false,$clock);
$first=q("SELECT * FROM sc_alert_incidents WHERE agent_id=? AND kind='agent_offline' AND active_key IS NOT NULL",[$aid])->fetch();
if(!$first||count($sent)!==2||alSettings()['last_cron']!==null)throw new RuntimeException('Offline alert not sent twice, or manual scan changed cron');
alRun(false,$clock+1);
if(count($sent)!==2||(int)q("SELECT COUNT(*) FROM sc_alert_incidents WHERE agent_id=? AND kind='agent_offline'",[$aid])->fetchColumn()!==1)throw new RuntimeException('Duplicate alert on persistent offline');
q('UPDATE sc_agents SET last_seen=FROM_UNIXTIME(?) WHERE id=?',[$clock+2,$aid]);
alRun(true,$clock+2);
if(count($sent)!==4||(int)alSettings()['last_cron']!==$clock+2||q('SELECT resolution FROM sc_alert_incidents WHERE id=?',[$first['id']])->fetchColumn()!=='recovered')throw new RuntimeException('Recovery or cron confirmation missing');
$transportResult='uncertain';q('UPDATE sc_agents SET last_seen=FROM_UNIXTIME(?) WHERE id=?',[$clock-240,$aid]);alRun(false,$clock+3);
if(count($sent)!==6)throw new RuntimeException('Repeated incident was not distinct');
$second=q("SELECT id FROM sc_alert_incidents WHERE agent_id=? AND kind='agent_offline' AND active_key IS NOT NULL",[$aid])->fetchColumn();
alRun(false,$clock+400);
if(count($sent)!==6||(int)q("SELECT COUNT(*) FROM sc_alert_outbox WHERE incident_id=? AND status='uncertain'",[$second])->fetchColumn()!==2)throw new RuntimeException('Ambiguous delivery duplicated');
q('UPDATE sc_agents SET last_seen=FROM_UNIXTIME(?) WHERE id=?',[$clock+401,$aid]);alRun(false,$clock+401);
if(count($sent)!==6)throw new RuntimeException('Recovery sent without accepted opening');
echo "PASS: alarm migration, encrypted token, offline deduplication, recovery, ambiguous-send guard, cron recorded only on automatic pass\n";

$transportResult='retry';
q('UPDATE sc_agents SET last_seen=FROM_UNIXTIME(?) WHERE id=?',[$clock-240,$aid]);
alRun(false,$clock+402);
if(count($sent)!==8)throw new RuntimeException('Known-rejection retry not recorded');
alRun(false,$clock+403);
if(count($sent)!==8)throw new RuntimeException('Retry happened before backoff');
$transportResult='sent';alRun(false,$clock+702);
if(count($sent)!==10)throw new RuntimeException('Known rejection not retried after backoff');
q('UPDATE sc_agents SET last_seen=FROM_UNIXTIME(?) WHERE id=?',[$clock+703,$aid]);alRun(false,$clock+703);
if(count($sent)!==12)throw new RuntimeException('Recovery after successful retry missing');
q("INSERT INTO sc_alert_rules(scope,kind,monitor,telegram,email) VALUES(?,'youtube_error',1,0,1)",[$aid]);
alRun(false,$clock+704);
$ytIncident=q("SELECT id FROM sc_alert_incidents WHERE event_id=? AND kind='youtube_error' AND active_key IS NOT NULL",[$other])->fetchColumn();
if(!$ytIncident||count($sent)!==13)throw new RuntimeException('Existing future YouTube error not notified when enabled');
q("UPDATE sc_yt_jobs SET status='ready' WHERE event_id=?",[$other]);
alRun(false,$clock+705);
if(q('SELECT resolution FROM sc_alert_incidents WHERE id=?',[$ytIncident])->fetchColumn()!=='recovered'||count($sent)!==14)throw new RuntimeException('Future broadcast repair not seen outside event window');
echo "PASS: bounded retry backoff and future YouTube error recovery\n";

// 0.9.1: an indefinite extension survives beyond the old planned end (no SQL
// JSON functions required). A corrupted override must not break the monitor.
$oldId=randomToken(16);$times=scheduleTimes($clock-3*86400,60,10,1,1,2);
q('INSERT INTO sc_schedule_events(id,agent_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
    array_merge([$oldId,$aid,'Diretta prolungata','HD','Messa'],array_values($times)));
$override=['event_id'=>$oldId,'revision'=>1,'mode'=>'extend','at'=>$clock-3*86400+60,'until'=>0];
q("INSERT INTO sc_override_state(agent_id,token,remote_enabled,current_json,synced_at) VALUES(?,?,1,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE current_json=VALUES(current_json)",[$aid,randomToken(16),json_encode($override,JSON_THROW_ON_ERROR)]);
$signals=alSignals(alSettings(),$clock+706);
if(!isset($signals[alKey('stream_interrupted',$aid,$oldId,1)]))throw new RuntimeException('Extended event lost beyond planned window');
q('UPDATE sc_override_state SET current_json=? WHERE agent_id=?',['{broken',$aid]);
$signals=alSignals(alSettings(),$clock+707);
if(isset($signals[alKey('stream_interrupted',$aid,$oldId,1)]))throw new RuntimeException('Invalid override included in old events');
q('UPDATE sc_override_state SET current_json=NULL WHERE agent_id=?',[$aid]);
echo "PASS: validated override IDs preserve extended monitoring without SQL JSON dependency\n";

require __DIR__.'/../webapp/private/updates.php';
ensureUpdateSchema();ensureUpdateSchema();
if((int)q('SELECT COUNT(*) FROM sc_update_catalog')->fetchColumn()!==1||
   (int)q('SELECT COUNT(*) FROM sc_update_jobs')->fetchColumn()!==0||
   (int)q('SELECT COUNT(*) FROM sc_schedule_events')->fetchColumn()<1)
    throw new RuntimeException('Update additive migration failed');
echo "PASS: additive update migration preserves existing schedule\n";

// 0.11.0: additive reporting and deterministic samples; run on both MySQL and MariaDB.
require __DIR__.'/../webapp/private/reports.php';
ensureReportSchema();ensureReportSchema();
function rptDbCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
$reportAgent=randomToken(16);$reportOld=randomToken(16);
foreach([$reportAgent,$reportOld] as $reportAid)
    q('INSERT INTO sc_agents(id,label,hostname,agent_version,token_hash,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',[$reportAid,'Report fixture','fixture','0.10.2',tokenHash(randomToken())]);
$rt=time()-7200;$reportEvent=randomToken(16);$times=scheduleTimes($rt+30,60,10,1,1,2);
q('INSERT INTO sc_schedule_events(id,agent_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
    [$reportEvent,$reportAgent,'Report event','HD','Default',$times['start_at'],$times['end_at'],$times['prepare_at'],$times['stream_at'],$times['stop_at'],$times['close_at']]);
q("INSERT INTO sc_schedule_results(event_id,revision,phase,outcome,code,observed_at,received_at) VALUES(?,1,'start','ok','verified',?,UTC_TIMESTAMP())",[$reportEvent,$rt-28]);
q("INSERT INTO sc_schedule_results(event_id,revision,phase,outcome,code,observed_at,received_at) VALUES(?,1,'stop','ok','verified',?,UTC_TIMESTAMP())",[$reportEvent,$rt+70]);
$sample=static fn(int $seconds,int $kbps,int $skipped,int $frames,int $congestion=0):array=>['stream_seconds'=>$seconds,'stream_kbps'=>$kbps,'stream_skipped'=>$skipped,'stream_frames'=>$frames,'congestion_pct'=>$congestion];
reportObserve($reportAgent,'streaming',$sample(30,4000,10,1000),$rt);
reportObserve($reportAgent,'streaming',$sample(30,999999,20,2000),$rt); // duplicate
reportObserve($reportAgent,'ready',null,$rt-1); // old heartbeat cannot close it
reportObserve($reportAgent,'streaming',$sample(40,9000,13,1200),$rt+10);
reportObserve($reportAgent,'reconnecting',$sample(60,9900,20,1500,50),$rt+30);
reportObserve($reportAgent,'reconnecting',null,$rt+35);
reportObserve($reportAgent,'streaming',$sample(90,6000,22,2000,10),$rt+60);
reportObserve($reportAgent,'ready',null,$rt+70);
reportObserve($reportAgent,'ready',null,$rt+71);
$rr=q('SELECT * FROM sc_report_sessions WHERE agent_id=?',[$reportAgent])->fetchAll();
rptDbCheck(count($rr)===1&&(int)$rr[0]['samples']===3&&(int)$rr[0]['reconnects']===1&&reportMean($rr[0],'bitrate')===5000.0&&(int)$rr[0]['skipped_delta']===12&&$rr[0]['end_reason']==='observed_stop','one session, throttling, duplicate and older samples, reconnect and counters');
[$sql,$params,$order]=reportQuery('sessions',$rt-100,$rt+400,$reportAgent,'all','all',$rt+80);
$associated=q("$sql ORDER BY $order",$params)->fetchAll();
rptDbCheck(count($associated)===1&&$associated[0]['event_id']===$reportEvent&&$associated[0]['report_state']==='early_stop','unique verified start association and observed earlier end');
$group=q("SELECT agent_id,regia,channel_id,channel,COUNT(*) AS total,SUM(bitrate_sum) AS b FROM ($sql) report_group GROUP BY agent_id,regia,channel_id,channel",$params)->fetch();
rptDbCheck((int)$group['total']===1&&(float)$group['b']===10000.0,'grouped report query');
$ambiguous=randomToken(16);
q('INSERT INTO sc_schedule_events(id,agent_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
    [$ambiguous,$reportAgent,'Ambiguous candidate','HD','Default',$times['start_at'],$times['end_at'],$times['prepare_at'],$times['stream_at'],$times['stop_at'],$times['close_at']]);
q("INSERT INTO sc_schedule_results(event_id,revision,phase,outcome,code,observed_at,received_at) VALUES(?,1,'start','ok','verified',?,UTC_TIMESTAMP())",[$ambiguous,$rt-27]);
$unmatched=q($sql,$params)->fetch();
rptDbCheck($unmatched['event_id']===null,'ambiguous schedule correlation deliberately omitted');
q('UPDATE sc_schedule_events SET canceled=1 WHERE id=?',[$ambiguous]);

[$sql,$params]=reportQuery('events',$rt-100,$rt+400,$reportAgent,'none','completed',$rt+80);
rptDbCheck(count(q($sql,$params)->fetchAll())===1,'filtered scheduler results query');
[$sql,$params]=reportQuery('actions',$rt-100,$rt+400,$reportAgent,'all','all',$rt+80);
rptDbCheck(count(q($sql,$params)->fetchAll())===0,'actions union valid and scoped');
reportObserve($reportAgent,'streaming',$sample(0,5000,0,10),$rt+100);
reportObserve($reportAgent,'unreachable',null,$rt+150);
$r2=reportMaintenance($rt+191);
rptDbCheck($r2['closed']>=1&&q("SELECT end_reason FROM sc_report_sessions WHERE agent_id=? AND first_seen=?",[$reportAgent,$rt+100])->fetchColumn()==='lost_contact','missing contact closes observation as uncertain via cron');
reportObserve($reportAgent,'streaming',$sample(100,5000,0,100),$rt+200);
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_report_sessions WHERE agent_id=?',[$reportAgent])->fetchColumn()===3,'restart after gap creates distinct observed segment');
$oldTime=$rt-32*86400;
reportObserve($reportOld,'streaming',$sample(0,4000,0,1),$oldTime);
reportObserve($reportOld,'ready',null,$oldTime+30);
q('UPDATE sc_report_settings SET retention_days=30 WHERE id=1');reportMaintenance(time());
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_report_sessions WHERE agent_id=?',[$reportOld])->fetchColumn()===0
    &&(int)q('SELECT COUNT(*) FROM sc_schedule_results WHERE event_id=?',[$reportEvent])->fetchColumn()===2
    &&(int)q('SELECT COUNT(*) FROM sc_obs_commands WHERE id=?',[$cid])->fetchColumn()===1,'retention removes old aggregates, leaves operational data intact');
q('UPDATE sc_report_settings SET retention_days=180 WHERE id=1');

// 0.12.0: encrypted snapshot round trip into a separate disposable CI database.
// Never reset/drop a user's database. The CI workflow creates an empty one.
require __DIR__.'/../webapp/private/backup.php';
require __DIR__.'/../webapp/private/maintenance.php';
ensureBackupSchema();ensureMaintenanceSchema();
// 0.12.1: archive is display-only, acknowledgment is durable and bounded cleanup
// does not delete operational evidence.
$oldEvent=q('SELECT * FROM sc_schedule_events WHERE id=?',[$oldId])->fetch();
$db->beginTransaction();scheduleArchive($oldEvent,time());$db->commit();
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_schedule_archive WHERE event_id=?',[$oldId])->fetchColumn()===1&&q('SELECT id FROM sc_schedule_events WHERE id=?',[$oldId])->fetchColumn()===$oldId,'past occurrence archive preserves event');
try{scheduleArchive(q('SELECT * FROM sc_schedule_events WHERE id=?',[$futureIds['singleB']])->fetch(),time());throw new RuntimeException('Future archive allowed');}catch(DomainException){echo "PASS: future occurrence archive refused\n";}
$histKey=alKey('start_failed',$aid,$oldId,1);
q("INSERT INTO sc_alert_incidents(active_key,kind,agent_id,event_id,agent_label,event_label,detail,opened_at,seen_at) VALUES(?,'start_failed',?,?,'Fixture','Historical','Fixture',?,?)",[$histKey,$aid,$oldId,time()-100,time()]);
$hist=(string)$db->lastInsertId();
$before=alSummary(time())['open'];
$db->beginTransaction();alAcknowledge($hist,time());$db->commit();
rptDbCheck(alSummary(time())['open']===$before-1&&q('SELECT active_key FROM sc_alert_incidents WHERE id=?',[$hist])->fetchColumn()===$histKey,'ack hides historical alarm but preserves deduplication key');
q("INSERT INTO sc_alert_incidents(active_key,kind,detail,opened_at,seen_at) VALUES(?,'agent_offline','Live fixture',?,?)",[hash('sha256','live-fixture'),time(),time()]);
$liveAlert=(string)$db->lastInsertId();
try{alAcknowledge($liveAlert,time());throw new RuntimeException('Active outage acknowledged');}catch(DomainException){echo "PASS: active outage cannot be acknowledged\n";}
q("INSERT INTO sc_alert_incidents(kind,detail,opened_at,seen_at,resolved_at) VALUES('cron_late','Closed fixture',?,?,?)",[time()-100,time(),time()]);
$closedAlert=(string)$db->lastInsertId();alPurgeClosed();
rptDbCheck(!q('SELECT id FROM sc_alert_incidents WHERE id=?',[$closedAlert])->fetchColumn()&&q('SELECT id FROM sc_alert_incidents WHERE id=?',[$liveAlert])->fetchColumn()!==false,'closed cleanup preserves active faults');
q("INSERT INTO sc_audit(actor,action,subject,created_at) VALUES('fixture','old.audit','',DATE_SUB(UTC_TIMESTAMP(),INTERVAL 200 DAY))");
q("INSERT INTO sc_audit(actor,action,subject,created_at) VALUES('fixture','new.audit','',UTC_TIMESTAMP())");
maintenanceRetention(180);auditCleanup(time());
rptDbCheck((int)q("SELECT COUNT(*) FROM sc_audit WHERE action='old.audit'")->fetchColumn()===0&&(int)q("SELECT COUNT(*) FROM sc_audit WHERE action='new.audit'")->fetchColumn()===1&&q('SELECT id FROM sc_schedule_events WHERE id=?',[$oldId])->fetchColumn()===$oldId,'retention removes old audit only');
// 0.12.3 recovery creates only a new revision, preserving the original ID,
 // immutable receipts and existing broadcast. Exercise the additive migration.
q('DROP TABLE sc_schedule_retries');
ensureScheduleSchema();ensureScheduleSchema();
$retryAgent=randomToken(16);$retryId=randomToken(16);$retryRequest=randomToken(16);$rtNow=time();
q('INSERT INTO sc_agents(id,label,hostname,agent_version,token_hash,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',[$retryAgent,'Recovery fixture','recovery','0.12.3',tokenHash(randomToken())]);
$rtTimes=scheduleTimes($rtNow-120,60,10,1,1,2);
q('INSERT INTO sc_schedule_events(id,agent_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',
    array_merge([$retryId,$retryAgent,'Recovery fixture','HD','Messa'],array_values($rtTimes)));
q("INSERT INTO sc_schedule_results(event_id,revision,phase,outcome,code,observed_at,received_at) VALUES(?,1,'prepare','ok','verified',?,UTC_TIMESTAMP()),(?,1,'start','failed','changed',?,UTC_TIMESTAMP())",[$retryId,$rtNow-600,$retryId,$rtNow-60]);
$retryTid=randomToken(16);
q('INSERT INTO sc_yt_templates(id,label,channel_id,agent_id,profile_name,stream_id,default_title,description,privacy,made_for_kids,dvr) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
   [$retryTid,'Recovery fixture','UC_fixture',$retryAgent,'HD','stream_retry_fixture','Recovery fixture','Fixture','private',0,1]);
q("INSERT INTO sc_yt_jobs(event_id,template_id,broadcast_id,status,remote_status,updated_at) VALUES(?,?,?,'ready','ready',UTC_TIMESTAMP())",[$retryId,$retryTid,'retry_fixture_video']);
$req=['id'=>$retryRequest,'event_id'=>$retryId,'revision'=>1];

$db->beginTransaction();$grant=scheduleRetryGrant($retryAgent,$req,$rtNow,true,null);$db->commit();
$retryRow=scheduleRetryContext(q('SELECT * FROM sc_schedule_events WHERE id=?',[$retryId])->fetch());
rptDbCheck($grant['grant']['revision']===2&&$retryRow['retry_only']&&(int)$retryRow['start_at']===$rtTimes['start_at']&&(int)$retryRow['stop_at']===$rtTimes['stop_at']&&
    (int)q('SELECT COUNT(*) FROM sc_schedule_results WHERE event_id=? AND revision=1',[$retryId])->fetchColumn()===2,'new revision retains timings and previous outcomes');
rptDbCheck(ytJob($retryId)['broadcast_id']==='retry_fixture_video'&&ytJob($retryId)['status']==='ready','exact broadcast retained');
rptDbCheck(scheduleWire($retryRow)['canceled']&&!scheduleWire($retryRow,true)['canceled']&&scheduleWire($retryRow,true)['retry_only'],'old agents cannot execute recovery revision');
$db->beginTransaction();$replay=scheduleRetryGrant($retryAgent,array_replace($req,['revision'=>2]),$rtNow,true,null);$db->commit();
rptDbCheck($replay['code']==='changed','duplicate grant request cannot mint another revision');
$source=$db;$sourceCfg=$cfg;
$originalUser=q("SELECT * FROM sc_users WHERE email='original@example.invalid'")->fetch();
$oldHash=q('SELECT token_hash FROM sc_agents WHERE id=?',[$aid])->fetchColumn();
$thumb="\x89PNG\r\n\x1a\n\x00fixture\xff";
q('UPDATE sc_yt_templates SET thumb_mime=?,thumbnail=? WHERE id=?',['image/png',$thumb,$tid]);
q('UPDATE sc_yt_settings SET cron_hash=? WHERE id=1',[tokenHash('fixture-cron')]);
$pending=randomToken(16);
q("INSERT INTO sc_obs_commands(id,agent_id,action,actor_id,actor_version,created_at,expires_at) VALUES(?,?,'start_stream',?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND))",[$pending,$aid,$originalUser['id'],$originalUser['auth_version']]);
$m=backupSnapshot($db,$cfg);
$rpt=backupValidate(backupDecrypt(backupEncrypt(json_encode($m,JSON_THROW_ON_ERROR),'fixture-passphrase-only'),'fixture-passphrase-only'));
$rowsById=array_column($rpt['tables']['sc_agents']['rows'],null,'id');
rptDbCheck($rowsById[$aid]['token_hash']!==$oldHash&&$rpt['tables']['sc_yt_settings']['rows'][0]['cron_hash']===null,'backup omits old agent and cron credentials');
$target=connectDatabase(array_replace($cfg,['db_name'=>'streamcontrol_restore']));
backupRestore($target,$rpt);
$db=$target;$cfg=array_replace($cfg,['db_name'=>'streamcontrol_restore','app_key'=>$rpt['app_key']]);
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_schedule_archive WHERE event_id=?',[$oldId])->fetchColumn()===1&&(int)q('SELECT COUNT(*) FROM sc_alert_ack WHERE incident_id=?',[$hist])->fetchColumn()===1&&(int)q('SELECT audit_days FROM sc_maintenance_settings WHERE id=1')->fetchColumn()===180,'maintenance metadata included in backup');
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_schedule_retries WHERE event_id=? AND revision=2',[$retryId])->fetchColumn()===1,'retry authorization marker included in backup');
$restored=q("SELECT * FROM sc_users WHERE email='original@example.invalid'")->fetch();
rptDbCheck($restored['password_hash']===$originalUser['password_hash']&&$restored['totp_secret']===$originalUser['totp_secret']&&(string)$restored['auth_version']!==(string)$originalUser['auth_version']&&unseal($restored['totp_secret'],hex2bin($rpt['app_key']))!=='','password/MFA restored with new session generation');
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_recovery')->fetchColumn()===0&&(int)q('SELECT COUNT(*) FROM sc_pairings')->fetchColumn()===0&&(int)q('SELECT COUNT(*) FROM sc_user_tokens')->fetchColumn()===0,'recovery codes and pairing links not restored');
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_agents WHERE revoked_at IS NULL')->fetchColumn()===0&&q('SELECT token_hash FROM sc_agents WHERE id=?',[$aid])->fetchColumn()!==$oldHash,'all old agents revoked');
rptDbCheck((int)q('SELECT canceled FROM sc_schedule_events WHERE id=?',[$futureIds['singleB']])->fetchColumn()===1&&q('SELECT outcome FROM sc_obs_commands WHERE id=?',[$pending])->fetchColumn()==='canceled','future events archived and pending commands canceled');
rptDbCheck((int)q("SELECT COUNT(*) FROM sc_yt_jobs WHERE status IN ('queued','working','staged','ready')")->fetchColumn()===0&&q('SELECT cron_hash FROM sc_yt_settings WHERE id=1')->fetchColumn()===null,'YouTube actions and cron not revived');
rptDbCheck(q('SELECT thumbnail FROM sc_yt_templates WHERE id=?',[$tid])->fetchColumn()===$thumb&&ytUnseal(q('SELECT client_secret FROM sc_yt_settings WHERE id=1')->fetchColumn())==='secret','binary thumbnail and OAuth preserved');
rptDbCheck((int)q('SELECT COUNT(*) FROM sc_update_agents')->fetchColumn()===0&&(int)q('SELECT COUNT(*) FROM sc_report_track')->fetchColumn()===0,'live state not restored');
try{backupRestore($target,$rpt);throw new RuntimeException('Refused restore should fail');}catch(DomainException){echo "PASS: nonempty destination refused\n";}
$fresh=randomToken(16);q('INSERT INTO sc_agents(id,label,hostname,agent_version,token_hash,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',[$fresh,'New regia','fresh','0.12.0',tokenHash(randomToken())]);
$db->beginTransaction();accountLock();backupTransfer($aid,$fresh,$restored);$db->commit();
rptDbCheck(q('SELECT agent_id FROM sc_yt_templates WHERE id=?',[$tid])->fetchColumn()===$fresh&&(int)q('SELECT COUNT(*) FROM sc_schedule_events WHERE agent_id=?',[$fresh])->fetchColumn()===0,'new regia receives model configuration, not old schedule');
$db=$source;$cfg=$sourceCfg;
rptDbCheck(q('SELECT token_hash FROM sc_agents WHERE id=?',[$aid])->fetchColumn()===$oldHash&&q('SELECT outcome FROM sc_obs_commands WHERE id=?',[$pending])->fetchColumn()===null,'source database unchanged');
