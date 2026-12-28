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
    ||(int)q('SELECT COUNT(*) FROM sc_obs_command_targets')->fetchColumn()!==0)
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
catalogHeartbeat($aid,$snapshot,['profiles'=>['HD'],'collections'=>['Messa']],[]);
catalogHeartbeat($aid,['state'=>'closed'],null,[]);
ensureObsSchema();
if((catalogForAgent($aid)['profiles']['names']??[])!==['HD'])throw new RuntimeException('Catalog lost during closed heartbeat/migration.');
echo "PASS: additive 0.2.2 migration and persistent offline catalog\n";

require __DIR__.'/../webapp/private/schedule.php';
ensureScheduleSchema();ensureScheduleSchema();
foreach(['sc_schedule_state','sc_schedule_events','sc_schedule_results'] as $table)
    if((int)q("SELECT COUNT(*) FROM $table")->fetchColumn()!==0)throw new RuntimeException('Unexpected scheduler data.');
scheduleBump($aid);scheduleBump($aid);
if((int)q('SELECT revision FROM sc_schedule_state WHERE agent_id=?',[$aid])->fetchColumn()!==2||
   (int)q('SELECT COUNT(*) FROM sc_obs_commands WHERE id=?',[$cid])->fetchColumn()!==1)
    throw new RuntimeException('Schedule migration or revision failed.');
echo "PASS: additive scheduler migration and per-agent revision\n";
