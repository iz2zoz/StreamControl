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
ensureObsSchema();ensureObsSchema();
if((int)q('SELECT COUNT(*) FROM sc_obs_status')->fetchColumn()!==0)throw new RuntimeException('Unexpected telemetry.');
echo "PASS: additive OBS schema migration\n";
$aid=randomToken(16);$cid=randomToken(16);
q('INSERT INTO sc_agents(id,label,hostname,agent_version,token_hash,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',[$aid,'fixture','fixture','0.2.0',tokenHash(randomToken())]);
q("INSERT INTO sc_obs_commands(id,agent_id,action,actor_id,actor_version,created_at,expires_at) VALUES(?,?,?,?,?,DATE_SUB(UTC_TIMESTAMP(),INTERVAL 120 SECOND),DATE_SUB(UTC_TIMESTAMP(),INTERVAL 60 SECOND))",[$cid,$aid,'start_stream',$id,1]);
$snapshot=['state'=>'ready','recording'=>false,'safe_to_close'=>true,'remote_enabled'=>true];
$db->beginTransaction();
accountLock();q('SELECT id FROM sc_agents WHERE id=? FOR UPDATE',[$aid]);
if(obsHeartbeat($aid,$snapshot,null)!==null)throw new RuntimeException('Expired command delivered.');
$db->commit();
$command=q('SELECT * FROM sc_obs_commands WHERE id=?',[$cid])->fetch();
if($command['dispatched_at']!==null||obsCommandLabel($command)!=='Scaduto senza invio')throw new RuntimeException('Expired command status incorrect.');
echo "PASS: expired OBS command not delivered\n";
