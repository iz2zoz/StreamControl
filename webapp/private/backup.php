<?php
declare(strict_types=1);
// Fixed-format authenticated backup; never execute SQL or paths from user input.
const SC_BACKUP_MAGIC="SCBK1\n";
const SC_BACKUP_ITER=600000;
const SC_BACKUP_MAX=12*1024*1024;
const SC_BACKUP_ROWS=20000;
const SC_BACKUP_VERSION='0.12.3';
const SC_BACKUP_TABLES=[
    'sc_users','sc_account_meta','sc_agents','sc_audit','sc_obs_commands','sc_obs_command_targets','sc_obs_catalog',
    'sc_schedule_events','sc_schedule_results','sc_override_commands','sc_yt_settings','sc_yt_channels','sc_yt_templates','sc_yt_jobs',
    'sc_alert_settings','sc_alert_rules','sc_alert_incidents','sc_report_settings','sc_report_sessions','sc_update_catalog','sc_update_jobs','sc_backup_recovery','sc_schedule_archive','sc_alert_ack','sc_maintenance_settings','sc_schedule_retries'
];
const SC_BACKUP_SCHEMAS=['schema.sql','accounts_schema.sql','obs_schema.sql','schedule_schema.sql','youtube_schema.sql','alerts_schema.sql','report_schema.sql','update_schema.sql','backup_schema.sql','maintenance_schema.sql'];
function backupPassValid(string $pass): bool {return strlen($pass)>=16&&strlen($pass)<=256&&!str_contains($pass,"\0");}
function backupEncrypt(string $plain,string $pass): string {
    if(!backupPassValid($pass)||strlen($plain)>SC_BACKUP_MAX)throw new DomainException('Passphrase o dimensione non valida.');
    $salt=random_bytes(16);$iv=random_bytes(12);$aad=SC_BACKUP_MAGIC.$salt.$iv;
    $key=hash_pbkdf2('sha256',$pass,$salt,SC_BACKUP_ITER,32,true);
    $cipher=openssl_encrypt($plain,'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,$tag,$aad,16);
    if($cipher===false||strlen($tag)!==16)throw new RuntimeException('Cifratura non riuscita.');
    return $aad.$tag.$cipher;
}
function backupDecrypt(string $blob,string $pass): string {
    $n=strlen(SC_BACKUP_MAGIC);
    if(!backupPassValid($pass)||strlen($blob)<$n+45||strlen($blob)>SC_BACKUP_MAX+$n+44||!str_starts_with($blob,SC_BACKUP_MAGIC))
        throw new DomainException('File di backup o passphrase non validi.');
    $salt=substr($blob,$n,16);$iv=substr($blob,$n+16,12);$aad=substr($blob,0,$n+28);
    $key=hash_pbkdf2('sha256',$pass,$salt,SC_BACKUP_ITER,32,true);
    $plain=openssl_decrypt(substr($blob,$n+44),'aes-256-gcm',$key,OPENSSL_RAW_DATA,$iv,substr($blob,$n+28,16),$aad);
    if($plain===false)throw new DomainException('Backup non decifrabile: passphrase errata o file alterato.');
    return $plain;
}
function ensureBackupSchema(): void {
    global $db;
    if(!(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_backup_recovery'")->fetchColumn())
        $db->exec((string)file_get_contents(__DIR__.'/backup_schema.sql'));
}
function backupColumns(PDO $db,string $table): array {
    if(!in_array($table,SC_BACKUP_TABLES,true))throw new DomainException('Tabella backup non ammessa.');
    $s=$db->prepare('SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? ORDER BY ordinal_position');$s->execute([$table]);
    $cols=$s->fetchAll(PDO::FETCH_COLUMN);
    if(!$cols)throw new DomainException('Schema backup incompleto.');
    foreach($cols as $c)if(!preg_match('/^[a-z][a-z0-9_]*$/D',$c))throw new DomainException('Schema backup non compatibile.');
    return $cols;
}
function backupEncodeRow(string $table,array $row): array {
    // All credentials for old agents and external cron are intentionally omitted.
    if($table==='sc_agents')$row['token_hash']=tokenHash(randomToken());
    if($table==='sc_yt_settings')$row['cron_hash']=null;
    if($table==='sc_yt_templates'&&$row['thumbnail']!==null)$row['thumbnail']=base64_encode($row['thumbnail']);
    return $row;
}
function backupSnapshot(PDO $db,array $cfg): array {
    // A repeatable-read consistent snapshot of InnoDB tables; no DDL within the transaction.
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');$db->exec('SET TRANSACTION READ ONLY');$db->beginTransaction();
    try{
        $manifest=['schema'=>1,'version'=>SC_BACKUP_VERSION,'created_at'=>time(),'timezone'=>$cfg['timezone'],'app_key'=>$cfg['app_key'],'tables'=>[]];$bytes=0;$count=0;
        foreach(SC_BACKUP_TABLES as $table){
            $meta=$db->prepare('SELECT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?');$meta->execute([$table]);
            if(strcasecmp((string)$meta->fetchColumn(),'InnoDB')!==0)throw new DomainException('Schema non transazionale: backup interrotto.');
            $cols=backupColumns($db,$table);$list=implode(',',array_map(static fn($c)=>"`$c`",$cols));
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,false);
            $s=null;$rows=[];
            try{
                $s=$db->query("SELECT $list FROM `$table`");
                while($row=$s->fetch(PDO::FETCH_ASSOC)){
                $r=backupEncodeRow($table,$row);$bytes+=strlen(json_encode($r,JSON_THROW_ON_ERROR))+1;
                if(++$count>SC_BACKUP_ROWS||$bytes>SC_BACKUP_MAX-65536)throw new DomainException('Backup oltre il limite di 12 MiB / 20.000 righe. Usa un dump MySQL e il config privato tramite hosting.');
                    $rows[]=$r;
                }
            }finally{if($s)$s->closeCursor();$db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY,true);}
            $manifest['tables'][$table]=['columns'=>$cols,'rows'=>$rows];
        }
        $db->commit();return $manifest;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function backupValidate(string $plain): array {
    if(strlen($plain)>SC_BACKUP_MAX)throw new DomainException('Backup troppo grande.');
    try{$m=json_decode($plain,true,16,JSON_THROW_ON_ERROR);}catch(JsonException){throw new DomainException('Formato backup non valido.');}
    if(!is_array($m)||($m['schema']??null)!==1||!in_array($m['version']??null,['0.12.0','0.12.1',SC_BACKUP_VERSION],true)||
        !is_int($m['created_at']??null)||$m['created_at']<946684800||$m['created_at']>time()+300||
        !is_string($m['app_key']??null)||!preg_match('/^[0-9a-f]{64}$/D',$m['app_key'])||$m['app_key']===str_repeat('0',64)||
        !is_string($m['timezone']??null)||!in_array($m['timezone'],timezone_identifiers_list(),true)||!is_array($m['tables']??null))
        throw new DomainException('Manifest backup non compatibile con questa versione.');
    // 0.12.0 archives remain restorable: maintenance tables did not exist.
    if($m['version']==='0.12.0'){
        $new=['sc_schedule_archive'=>['event_id','archived_at'],'sc_alert_ack'=>['incident_id','acknowledged_at'],'sc_maintenance_settings'=>['id','audit_days','last_cleanup']];
        foreach($new as $table=>$columns){
            if(array_key_exists($table,$m['tables']))throw new DomainException('Elenco tabelle legacy non valido.');
            $m['tables'][$table]=['columns'=>$columns,'rows'=>[]];
        }
    }
    if(in_array($m['version'],['0.12.0','0.12.1'],true)){
        if(array_key_exists('sc_schedule_retries',$m['tables']))throw new DomainException('Elenco tabelle legacy non valido.');
        $m['tables']['sc_schedule_retries']=['columns'=>['event_id','revision','request_id','authorized_at'],'rows'=>[]];
    }
    $tables=$m['tables'];if(array_diff(array_keys($tables),SC_BACKUP_TABLES)||array_diff(SC_BACKUP_TABLES,array_keys($tables)))throw new DomainException('Elenco tabelle backup non valido.');
    $n=0;
    foreach(SC_BACKUP_TABLES as $table){
        $d=$tables[$table];
        if(!is_array($d)||!is_array($d['columns']??null)||!array_is_list($d['columns'])||!$d['columns']||count($d['columns'])>100||
            !is_array($d['rows']??null)||!array_is_list($d['rows']))throw new DomainException('Struttura tabella backup non valida.');
        foreach($d['columns'] as $c)if(!is_string($c)||!preg_match('/^[a-z][a-z0-9_]*$/D',$c))throw new DomainException('Colonna backup non ammessa.');
        if(count(array_unique($d['columns']))!==count($d['columns']))throw new DomainException('Colonne duplicate.');
        foreach($d['rows'] as $r){
            if(++$n>SC_BACKUP_ROWS||!is_array($r)||count($r)!==count($d['columns'])||array_diff($d['columns'],array_keys($r)))throw new DomainException('Riga backup non valida.');
            foreach($r as $v)if($v!==null&&!is_int($v)&&!is_float($v)&&!is_string($v))throw new DomainException('Valore backup non valido.');
        }
    }
    $admin=false;
    foreach($tables['sc_users']['rows'] as $u){
        if(($u['role']??'')!=='admin'||(int)($u['enabled']??0)!==1||(int)($u['reset_required']??1)!==0)continue;
        if(!is_string($u['password_hash']??null)||password_get_info($u['password_hash'])['algoName']==='unknown'||!is_string($u['totp_secret']??null))continue;
        try{if(strlen(b32decode(unseal($u['totp_secret'],hex2bin($m['app_key']))))===20)$admin=true;}catch(Throwable){}
    }
    if(!$admin)throw new DomainException('Il backup non ha un amministratore attivo con credenziali compatibili.');
    return $m;
}
function backupReceipt(array $m): array {
    return ['at'=>$m['created_at'],'timezone'=>$m['timezone'],'counts'=>array_map(static fn($t)=>count($t['rows']),$m['tables'])];
}
function backupRestore(PDO $db,array $m): void {
    // Never merge or overwrite a database, including a partially created schema.
    $lock='sc_restore_'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,40);
    $st=$db->prepare('SELECT GET_LOCK(?,5)');$st->execute([$lock]);if(!(int)$st->fetchColumn())throw new DomainException('Ripristino occupato.');
    try{
        if((int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()!==0)
            throw new DomainException('Il ripristino richiede un database completamente vuoto.');
        foreach(SC_BACKUP_SCHEMAS as $schema)foreach(explode(';',(string)file_get_contents(__DIR__.'/'.$schema)) as $sql)if(trim($sql)!=='')$db->exec($sql);
        $db->exec("ALTER TABLE sc_users ADD COLUMN role VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'viewer', ADD COLUMN auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1, ADD COLUMN reset_required TINYINT NOT NULL DEFAULT 0");
        $db->beginTransaction();
        try{
            foreach(SC_BACKUP_TABLES as $table){
                $cols=backupColumns($db,$table);$data=$m['tables'][$table];
                if(count($cols)!==count($data['columns'])||array_diff($cols,$data['columns']))throw new DomainException('Schema del backup diverso da quello di destinazione.');
                $sql='INSERT INTO `'.$table.'` ('.implode(',',array_map(static fn($c)=>"`$c`",$cols)).') VALUES ('.implode(',',array_fill(0,count($cols),'?')).')';
                $insert=$db->prepare($sql);
                foreach($data['rows'] as $row){
                    if($table==='sc_yt_templates'&&$row['thumbnail']!==null){
                        $decoded=base64_decode((string)$row['thumbnail'],true);
                        if($decoded===false||strlen($decoded)>2*1024*1024)throw new DomainException('Miniatura backup non valida.');
                        $row['thumbnail']=$decoded;
                    }
                    if($table==='sc_users')$row['auth_version']=random_int(1000000000,9000000000000000);
                    if($table==='sc_agents')$row['token_hash']=tokenHash(randomToken());
                    $insert->execute(array_map(static fn($c)=>$row[$c],$cols));
                }
            }
            // Only originally active regias may be mapped to a newly paired agent.
            $db->exec('INSERT IGNORE INTO sc_backup_recovery(old_agent_id,restored_at) SELECT id,UNIX_TIMESTAMP() FROM sc_agents WHERE revoked_at IS NULL');
            $db->exec('UPDATE sc_agents SET revoked_at=COALESCE(revoked_at,UTC_TIMESTAMP())');
            // Historical data remains. Future/active plan is archived, never rearmed.
            $s=$db->prepare('UPDATE sc_schedule_events SET canceled=1 WHERE close_at>=?');$s->execute([$m['created_at']]);
            $db->exec("UPDATE sc_obs_commands SET outcome=IF(dispatched_at IS NULL,'canceled','uncertain'),result_code='changed',finished_at=UTC_TIMESTAMP() WHERE outcome IS NULL");
            $db->exec("UPDATE sc_override_commands SET status='rejected',code='changed',updated_at=UTC_TIMESTAMP() WHERE status='queued'");
            $db->exec("UPDATE sc_yt_settings SET cron_hash=NULL,last_run=NULL");
            $db->exec("UPDATE sc_yt_jobs SET status=IF(status='deleted','deleted','uncertain'),replay_done=1,message=IF(status='deleted',message,'Ripristino: verifica manuale su YouTube'),updated_at=UTC_TIMESTAMP()");
            $db->exec("UPDATE sc_alert_settings SET telegram_enabled=0,email_enabled=0,last_cron=NULL,last_scan=NULL,config_version=config_version+1");
            $db->exec("UPDATE sc_alert_incidents SET active_key=NULL,resolved_at=COALESCE(resolved_at,seen_at),resolution=COALESCE(resolution,'ended')");
            $db->exec("UPDATE sc_report_sessions SET ended_at=last_seen,end_reason='lost_contact' WHERE ended_at IS NULL");
            $db->exec("UPDATE sc_report_settings SET last_cleanup=NULL");
            $db->exec("UPDATE sc_update_catalog SET envelope=NULL,version=NULL,manifest_hash=NULL,auto_refresh=0,checked_at=NULL,check_code=NULL");
            $db->exec("UPDATE sc_update_jobs SET state=IF(state='queued','canceled','unknown'),result_code='changed',finished_at=UNIX_TIMESTAMP() WHERE state IN ('queued','installing')");
            $db->exec("INSERT INTO sc_audit(actor,action,subject,created_at) VALUES('system:backup','backup.restored','safe-recovery',UTC_TIMESTAMP())");
            $db->commit();
        }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    }finally{$s=$db->prepare('SELECT RELEASE_LOCK(?)');$s->execute([$lock]);}
}
function backupTransfer(string $old,string $new,array $actor): int {
    // Caller holds authorization/account lock inside a transaction. The new ID is
    // fresh; the old ID and its plan remain archived. No credentials are copied.
    if(!preg_match('/^[0-9a-f]{32}$/D',$old)||!preg_match('/^[0-9a-f]{32}$/D',$new)||$old===$new)throw new DomainException('Regie non valide.');
    $r=q('SELECT * FROM sc_backup_recovery WHERE old_agent_id=? FOR UPDATE',[$old])->fetch();
    if(!$r||$r['new_agent_id']!==null)throw new DomainException('Regia di origine non ripristinabile.');
    $source=q('SELECT revoked_at FROM sc_agents WHERE id=? FOR UPDATE',[$old])->fetch();
    $target=q('SELECT revoked_at FROM sc_agents WHERE id=? FOR UPDATE',[$new])->fetch();
    if(!$source||$source['revoked_at']===null||!$target||$target['revoked_at']!==null||
        q('SELECT id FROM sc_schedule_events WHERE agent_id=? LIMIT 1',[$new])->fetchColumn()||
        q('SELECT id FROM sc_yt_templates WHERE agent_id=? LIMIT 1',[$new])->fetchColumn()||
        q('SELECT old_agent_id FROM sc_backup_recovery WHERE new_agent_id=?',[$new])->fetchColumn())
        throw new DomainException('Scegli una nuova regia associata, senza eventi o modelli.');
    $n=q('UPDATE sc_yt_templates SET agent_id=? WHERE agent_id=?',[$new,$old])->rowCount();
    q('INSERT IGNORE INTO sc_alert_rules(scope,kind,monitor,telegram,email) SELECT ?,kind,monitor,telegram,email FROM sc_alert_rules WHERE scope=?',[$new,$old]);
    q('UPDATE sc_backup_recovery SET new_agent_id=? WHERE old_agent_id=?',[$new,$old]);
    audit('user:'.$actor['id'],'backup.transfer',$new);return $n;
}
function backupUpload(array $file,string $pass): array {
    $path=$file['tmp_name']??null;$size=$file['size']??null;
    if(($file['error']??null)!==UPLOAD_ERR_OK||!is_string($path)||!is_int($size)||$size<=0||$size>SC_BACKUP_MAX+50||!is_uploaded_file($path))
        throw new DomainException('Caricamento non valido o oltre i limiti PHP/backup.');
    $blob=file_get_contents($path,false,null,0,SC_BACKUP_MAX+51);
    if($blob===false||strlen($blob)!==$size)throw new DomainException('File di backup incompleto.');
    return backupValidate(backupDecrypt($blob,$pass));
}
