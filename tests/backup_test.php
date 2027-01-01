<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/security.php';
require __DIR__.'/../webapp/private/backup.php';
function backupCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
function backupReject(callable $f,string $label): void {try{$f();}catch(DomainException){echo "PASS: $label\n";return;}throw new RuntimeException($label);}
$pass='fixture-passphrase-only';$plain='{"fixture":"secret payload"}';
$a=backupEncrypt($plain,$pass);$b=backupEncrypt($plain,$pass);
backupCheck($a!==$b&&backupDecrypt($a,$pass)===$plain&&!str_contains($a,$plain),'authenticated encryption and fresh salt/nonce');
backupReject(fn()=>backupDecrypt($a,'different fixture pass'),'wrong passphrase');
$bad=$a;$bad[strlen($bad)-1]=chr(ord($bad[strlen($bad)-1])^1);
backupReject(fn()=>backupDecrypt($bad,$pass),'tampered ciphertext');
$bad=$a;$bad[9]=chr(ord($bad[9])^1);
backupReject(fn()=>backupDecrypt($bad,$pass),'tampered header');
backupReject(fn()=>backupDecrypt(substr($a,0,45),$pass),'truncated backup');
backupReject(fn()=>backupEncrypt($plain,'short'),'weak length rejected');
$row=backupEncodeRow('sc_agents',['token_hash'=>'original-fixture-hash']);
backupCheck($row['token_hash']!=='original-fixture-hash','agent credential not exported');
backupCheck(backupEncodeRow('sc_yt_settings',['cron_hash'=>'original'])['cron_hash']===null,'cron token hash not exported');
backupCheck(backupEncodeRow('sc_yt_templates',['thumbnail'=>"\0\xff\x80"])['thumbnail']===base64_encode("\0\xff\x80"),'binary thumbnails safe in JSON');
$tables=[];foreach(SC_BACKUP_TABLES as $t)$tables[$t]=['columns'=>['id'],'rows'=>[]];
$appKey=randomToken();
$tables['sc_users']=['columns'=>['id','role','enabled','reset_required','password_hash','totp_secret'],'rows'=>[['id'=>1,'role'=>'admin','enabled'=>1,'reset_required'=>0,'password_hash'=>makePassword('fixture-password-only'),'totp_secret'=>seal(b32encode(random_bytes(20)),hex2bin($appKey))]]];
$m=['schema'=>1,'version'=>SC_BACKUP_VERSION,'created_at'=>time(),'timezone'=>'Europe/Rome','app_key'=>$appKey,'tables'=>$tables];
backupCheck(backupValidate(json_encode($m))['version']===SC_BACKUP_VERSION,'valid manifest shape');
$bad=$m;$bad['tables']['sc_users']['columns'][]='role';
backupReject(fn()=>backupValidate(json_encode($bad)),'duplicate column rejected');
$bad=$m;$bad['tables']['arbitrary_sql']=['columns'=>['id'],'rows'=>[]];
backupReject(fn()=>backupValidate(json_encode($bad)),'unknown table rejected');
$bad=$m;$bad['tables']['sc_users']['rows'][0]['role']='viewer';
backupReject(fn()=>backupValidate(json_encode($bad)),'admin required');
$bad=$m;$bad['tables']['sc_users']['columns'][0]='id) VALUES (0); --';
backupReject(fn()=>backupValidate(json_encode($bad)),'identifier injection rejected');
$bad=$m;$bad['app_key']=randomToken();
backupReject(fn()=>backupValidate(json_encode($bad)),'admin MFA requires matching application key');
$legacy=$m;$legacy['version']='0.12.0';
unset($legacy['tables']['sc_schedule_archive'],$legacy['tables']['sc_alert_ack'],$legacy['tables']['sc_maintenance_settings'],$legacy['tables']['sc_schedule_retries']);
backupCheck(isset(backupValidate(json_encode($legacy))['tables']['sc_schedule_archive']),'0.12.0 archives accept default empty maintenance tables');
