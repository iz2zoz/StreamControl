<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/alerts.php';
require dirname(__DIR__).'/private/reports.php';
require dirname(__DIR__).'/private/updates.php';
require dirname(__DIR__).'/private/backup.php';
require dirname(__DIR__).'/private/maintenance.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireAdmin();
if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)){http_response_code(405);exit;}
ensureObsSchema();ensureYoutubeSchema();ensureAlertsSchema();ensureReportSchema();ensureUpdateSchema();ensureBackupSchema();ensureMaintenanceSchema();
$error='';$notice=(string)($_SESSION['backup_notice']??'');unset($_SESSION['backup_notice']);$verified=null;
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');
    try{
        if(!rate('backup-user:'.$user['id'],12))throw new DomainException('Troppe richieste. Riprova tra alcuni minuti.');
        if($action==='export'){
            $pass=field('passphrase');
            if(!backupPassValid($pass)||!hash_equals($pass,field('confirm_passphrase')))throw new DomainException('Passphrase: almeno 16 byte, massimo 256; conferma identica.');
            $db->beginTransaction();accountLock();$actor=lockActor($user);
            if(!isAdmin($actor)||!verifyFactor($actor,field('current_password'),field('current_otp')))throw new DomainException('Password o nuovo codice MFA non validi.');
            audit('user:'.$actor['id'],'backup.authorized');$db->commit();
            $archive=backupSnapshot($db,$cfg);
            $plain=json_encode($archive,JSON_THROW_ON_ERROR);unset($archive);
            backupValidate($plain);
            $blob=backupEncrypt($plain,$pass);
            unset($pass,$plain);
            audit('user:'.$actor['id'],'backup.exported');
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="StreamControl-'.gmdate('Ymd-His').'.scbackup"');
            header('Content-Length: '.strlen($blob));echo $blob;exit;
        }elseif($action==='verify'){
            $verified=backupReceipt(backupUpload($_FILES['backup_file']??[],field('passphrase')));
            $notice='Autenticazione crittografica e struttura archivio verificate. Nessun dato importato.';
        }elseif($action==='transfer'){
            // No external calls. Use the same lock order as schedule edits.
            ytLock();
            try{
                $db->beginTransaction();accountLock();$actor=lockActor($user);
                if(!isAdmin($actor))throw new DomainException('Accesso amministratore richiesto.');
                $n=backupTransfer(field('old_agent'),field('new_agent'),$actor);$db->commit();
                $_SESSION['backup_notice']=$n.' modelli trasferiti. Verifica profili OBS, regole e palinsesto; nessun evento riarmato.';
            }finally{if($db->inTransaction())$db->rollBack();ytUnlock();}
            redirect('backup.php');
        }else throw new DomainException('Operazione non valida.');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof DomainException?$e->getMessage():'Operazione non riuscita. Controlla limiti PHP, spazio e log.';
        if(!($e instanceof DomainException))error_log('StreamControl backup: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
}
$recovery=q('SELECT r.old_agent_id,r.new_agent_id,a.label,b.label AS new_label FROM sc_backup_recovery r JOIN sc_agents a ON a.id=r.old_agent_id LEFT JOIN sc_agents b ON b.id=r.new_agent_id ORDER BY a.label')->fetchAll();
$targets=q("SELECT a.id,a.label FROM sc_agents a WHERE a.revoked_at IS NULL AND NOT EXISTS(SELECT 1 FROM sc_schedule_events e WHERE e.agent_id=a.id) AND NOT EXISTS(SELECT 1 FROM sc_yt_templates t WHERE t.agent_id=a.id) AND NOT EXISTS(SELECT 1 FROM sc_backup_recovery r WHERE r.new_agent_id=a.id) ORDER BY a.label")->fetchAll();
pageStart('Backup e ripristino',true);
?>
<div class="heading"><div><h1>Backup e ripristino</h1><p>Salva configurazione, palinsesto, modelli e storico in un archivio cifrato.</p></div></div>
<?php notice($error);notice($notice,'success'); ?>
<div class="setup-columns">
<section class="panel"><h2>Scarica backup centrale</h2>
<p>Include utenti e MFA, chiave applicativa, OAuth cifrato, modelli con miniature, regie, palinsesto, esiti, storico e impostazioni. Non comprende password database, file grafici/CSS, token di associazione attivi, codici di recupero MFA o segreto della firma GitHub.</p>
<p class="hint">AES-256-GCM con passphrase separata. Conservala offline: non può essere recuperata. Limite 12 MiB di dati serializzati e 20.000 righe; per installazioni maggiori usa un dump MySQL e copia il config privato via hosting.</p>
<form method="post" class="setup-next"><?= csrfField() ?><input type="hidden" name="action" value="export">
<label>Passphrase backup<input type="password" name="passphrase" minlength="16" maxlength="256" autocomplete="new-password" required></label>
<label>Conferma passphrase<input type="password" name="confirm_passphrase" minlength="16" maxlength="256" autocomplete="new-password" required></label>
<?php reauthFields(); ?><button>Genera e scarica archivio</button></form>
</section>
<section class="panel"><h2>Verifica archivio</h2><p>Verifica passphrase, integrità e struttura. Non modifica database e non esegue un ripristino di prova.</p>
<form method="post" enctype="multipart/form-data"><?= csrfField() ?><input type="hidden" name="action" value="verify">
<label>File .scbackup<input type="file" name="backup_file" accept=".scbackup,application/octet-stream" required></label>
<label>Passphrase<input type="password" name="passphrase" maxlength="256" autocomplete="off" required></label><button class="secondary">Verifica</button></form>
<?php if($verified): ?><div class="setup-next"><strong>Creato: <?= e(gmdate('Y-m-d H:i:s',$verified['at'])) ?> UTC</strong><p>Fuso: <?= e($verified['timezone']) ?></p><ul><li><?= e($verified['counts']['sc_agents']) ?> regie</li><li><?= e($verified['counts']['sc_users']) ?> utenti</li><li><?= e($verified['counts']['sc_schedule_events']) ?> eventi</li><li><?= e($verified['counts']['sc_yt_templates']) ?> modelli</li><li><?= e($verified['counts']['sc_report_sessions']) ?> sessioni OBS</li><li><?= e(array_sum($verified['counts'])) ?> righe totali</li></ul></div><?php endif; ?>
<p class="hint">Limiti hosting: upload <?= e((string)ini_get('upload_max_filesize')) ?>, POST <?= e((string)ini_get('post_max_size')) ?>.</p>
</section>
</div>
<section class="panel setup-next"><h2>Ripristino dopo un guasto</h2><ol class="setup-steps">
<li>Ferma agent e cron della vecchia installazione; verifica OBS e le dirette su YouTube.</li>
<li>Carica gli stessi sorgenti webapp in una nuova cartella con database completamente vuoto. Avvia <code>install.php</code>, autorizza con il file monouso e scegli «Ripristina da backup».</li>
<li>Accedi con password e autenticatore del backup. Rigenera i codici di recupero, verifica gli utenti, riassocia le regie, controlla OAuth, riprogramma gli eventi futuri e configura nuovamente cron e notifiche.</li>
</ol><p class="notice">Non si sovrascrive una installazione esistente. Tutte le vecchie associazioni vengono revocate. Eventi futuri archiviati come annullati, comandi pendenti annullati o incerti; nessuna modifica automatica alle dirette già create su YouTube.</p></section>
<?php if($recovery): ?><section class="panel setup-next"><h2>Recupera configurazione delle regie</h2><p>Associa prima una nuova regia in Setup sistema. Trasferisci i modelli YouTube e le regole di allarme dal record ripristinato, mantenendo lo storico originale. Rileva nuovamente i profili OBS e verifica le chiavi. Gli eventi precedenti non vengono trasferiti né riarmati.</p>
<?php foreach($recovery as $r): ?><div class="setup-mini-card"><strong><?= e($r['label']) ?></strong>
<?php if($r['new_agent_id']!==null): ?><small>Modelli trasferiti a <?= e($r['new_label']) ?></small>
<?php elseif($targets): ?><form method="post" class="setup-form"><?= csrfField() ?><input type="hidden" name="action" value="transfer"><input type="hidden" name="old_agent" value="<?= e($r['old_agent_id']) ?>"><label>Nuova regia<select name="new_agent" required><option value="">Scegli</option><?php foreach($targets as $t): ?><option value="<?= e($t['id']) ?>"><?= e($t['label']) ?></option><?php endforeach; ?></select></label><button class="secondary" data-confirm="Trasferire modelli e regole alla nuova regia? Gli eventi precedenti rimangono archiviati.">Trasferisci configurazione</button></form>
<?php else: ?><small>Prima associa una nuova regia senza modelli o eventi.</small><?php endif; ?></div><?php endforeach; ?></section><?php endif; ?>
<?php pageEnd(); ?>
