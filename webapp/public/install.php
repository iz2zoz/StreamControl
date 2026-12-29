<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/http.php';
require dirname(__DIR__) . '/private/config_writer.php';
require dirname(__DIR__) . '/private/backup.php';
require dirname(__DIR__) . '/private/view.php';
if (file_exists(dirname(__DIR__) . '/private/config.php')) {
    http_response_code(404); exit('Configurazione esistente. Per completare un’installazione incompleta aprire setup.php.');
}
sessionInit();
$error = '';
$authorized = (int)($_SESSION['install_authorized_until'] ?? 0) >= time();
if (!$authorized && (int)($_SESSION['install_challenge_until'] ?? 0) < time()) {
    $_SESSION['install_challenge'] = randomToken();
    $_SESSION['install_challenge_until'] = time()+900;
}
$challenge = (string)($_SESSION['install_challenge'] ?? '');
$filename = 'sc-install-' . $challenge . '.key';
$proof = dirname(__DIR__) . '/private/' . $filename;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf();
    $action = field('action');
    if ($action === 'download' && !$authorized && preg_match('/^[a-f0-9]{64}$/D',$challenge)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $challenge . "\n"; exit;
    }
    if ($action === 'activate' && !$authorized) {
        // The challenge belongs to this HTTPS session. Only someone who can
        // write on the hosting via FTP/file manager can provide the proof.
        clearstatcache(true,$proof);
        $valid = preg_match('/^[a-f0-9]{64}$/D',$challenge)
            && (int)($_SESSION['install_challenge_until'] ?? 0) >= time()
            && is_file($proof) && !is_link($proof)
            && filesize($proof) <= 128
            && hash_equals($challenge,trim((string)file_get_contents($proof)));
        if ($valid && @unlink($proof)) {
            session_regenerate_id(true);
            unset($_SESSION['install_challenge'],$_SESSION['install_challenge_until']);
            $_SESSION['install_authorized_until'] = time()+900;
            $_SESSION['csrf'] = randomToken();
            redirect('install.php');
        }
        $error = 'Autorizzazione non trovata o scaduta. Carica il file appena scaricato nella cartella private; verifica che PHP possa rimuoverlo.';
    } elseif (in_array($action,['database','restore'],true) && $authorized) {
        $host = trim(field('db_host')); $port = field('db_port'); $dbName = trim(field('db_name'));
        $dbUser = trim(field('db_user')); $password = field('db_password');
        $base = rtrim(trim(field('base_url')),'/'); $timezone = field('timezone');
        $url = parse_url($base);
        if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/D',$host)
            || !ctype_digit($port) || strlen($port)>5 || (int)$port<1 || (int)$port>65535
            || !preg_match('/^[A-Za-z0-9_$-]{1,64}$/D',$dbName)
            || $dbUser === '' || strlen($dbUser)>128 || strlen($password)>1024 || str_contains($password,"\0"))
            $error = 'Parametri database non validi.';
        elseif (!is_array($url) || !filter_var($base,FILTER_VALIDATE_URL) || ($url['scheme'] ?? '') !== 'https'
            || isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])
            || !preg_match('~^https://[^/?#@\s]+(?:/[^?#\s]*)?$~D',$base)
            || rtrim($url['path'] ?? '', '/') . '/' !== installCookiePath()
            || !in_array($timezone,timezone_identifiers_list(),true))
            $error = 'URL HTTPS o fuso orario non valido. L’URL deve terminare con la cartella pubblica attuale.';
        else {
            $candidate = ['db_host'=>$host,'db_port'=>(int)$port,'db_name'=>$dbName,'db_user'=>$dbUser,
                'db_password'=>$password,'app_key'=>randomToken(),'setup_key'=>randomToken(),
                'setup_enabled'=>true,'installed_via_wizard'=>true,'base_url'=>$base,'timezone'=>$timezone];
            try {
                if($action==='restore'){
                    if(field('confirm_restore')!=='1')throw new DomainException('Conferma il ripristino in un database vuoto e il blocco delle vecchie regie.');
                    $archive=backupUpload($_FILES['backup_file']??[],field('backup_pass'));
                    $candidate['app_key']=$archive['app_key'];$candidate['setup_key']='';$candidate['setup_enabled']=false;
                    $candidate['timezone']=$archive['timezone'];
                    // The lock also protects against a concurrent ordinary wizard on this directory.
                    withConfigLock(static function()use($candidate,$archive):void{
                        if(file_exists(dirname(__DIR__).'/private/config.php'))throw new DomainException('Configurazione già esistente.');
                        $target=connectDatabase($candidate);
                        backupRestore($target,$archive);
                        writeConfigUnderLock($candidate);
                    });
                    unset($_SESSION['install_authorized_until']);
                    $_SESSION['restored_notice']='Backup ripristinato. Accedi con le credenziali e il TOTP del backup. Le regie devono essere riassociate.';
                    session_regenerate_id(true);$_SESSION['csrf']=randomToken();
                    redirect('index.php');
                }
                $test = connectDatabase($candidate);
                // Reject a previous StreamControl schema: this wizard never
                // resets or takes ownership of an existing installation.
                $tables = $test->query('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
                foreach ($tables as $table) {
                    if (str_starts_with(strtolower($table),'sc_')) throw new DomainException('Tabelle StreamControl già presenti. Ripristina il config originale; non reinstallare.');
                }
                $test = null;
                writeConfig($candidate);
                unset($_SESSION['install_authorized_until']);
                $_SESSION['wizard_setup_key'] = $candidate['setup_key'];
                $_SESSION['wizard_setup_until'] = time()+900;
                session_regenerate_id(true);
                $_SESSION['csrf'] = randomToken();
                redirect('setup.php');
            } catch (DomainException $ex) { $error = $ex->getMessage(); }
            catch (Throwable $ex) {
                // Don't reveal DSN details, passwords, connection errors or paths.
                error_log('StreamControl installer: ' . get_class($ex));
                $error = $action==='restore'?'Ripristino non completato. Verifica permessi, limiti PHP e log. Se sono state create tabelle, usa un nuovo database vuoto; il config non viene sovrascritto.':'Connessione o salvataggio non riuscito. Verifica parametri MySQL, permessi e cartella private. Nessun dato del form è stato mostrato nei log.';
            }
        }
        unset($password,$candidate);
    } else {
        $error = 'Operazione non autorizzata. Ripeti la verifica del file.';
    }
}
$hostHeader = (string)($_SERVER['HTTP_HOST'] ?? '');
$defaultUrl = 'https://' . $hostHeader . rtrim(installCookiePath(),'/');
pageStart('Installazione guidata');
?>
<div class="panel auth-panel">
<p class="eyebrow">Installazione guidata · <?= $authorized ? '2/3' : '1/3' ?></p>
<h1><?= $authorized ? 'Collega il database' : 'Autorizza l’installazione' ?></h1>
<?php notice($error); ?>
<?php if (!$authorized): ?>
<p>Prima di inserire credenziali reali, verifica che la cartella <code>private</code> non sia raggiungibile via web. Preferisci posizionarla fuori dal document root.</p>
<ol class="setup-steps"><li>Scarica il file di autorizzazione monouso. Vale 15 minuti.</li>
<li>Caricalo, senza rinominarlo, nella cartella <code>private</code> attraverso FTPS/SFTP o il file manager dell’hosting. Non inviarlo a terzi.</li>
<li>Premi «Verifica autorizzazione» in questa stessa scheda.</li></ol>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="download"><button type="submit" class="secondary">Scarica file di autorizzazione</button></form>
<form method="post" class="setup-next"><?= csrfField() ?><input type="hidden" name="action" value="activate"><button type="submit">Verifica autorizzazione</button></form>
<?php else: ?>
<p>Inserisci i dati forniti da Aruba. Il database deve essere dedicato e non contenere già tabelle StreamControl. Le chiavi casuali saranno generate dal server e salvate direttamente nel config privato.</p>
<form method="post" enctype="multipart/form-data"><?= csrfField() ?>
<label>Host MySQL<input name="db_host" value="localhost" required maxlength="253" autocomplete="off"></label>
<label>Porta<input name="db_port" type="number" value="3306" required min="1" max="65535"></label>
<label>Nome database<input name="db_name" required maxlength="64" autocomplete="off"></label>
<label>Utente database<input name="db_user" required maxlength="128" autocomplete="off"></label>
<label>Password database<input name="db_password" type="password" maxlength="1024" autocomplete="new-password"></label>
<label>URL HTTPS dell’applicazione<input name="base_url" type="url" required value="<?= e($defaultUrl) ?>" maxlength="512"></label>
<label>Fuso orario<input name="timezone" value="Europe/Rome" required maxlength="64"></label>
<button name="action" value="database">Verifica database e crea configurazione</button>
<details class="setup-next"><summary>Ripristina da backup StreamControl</summary>
<p class="hint">Usa un database completamente vuoto e una cartella di installazione separata. Il ripristino importa il fuso orario del backup, disattiva cron remoto e notifiche, revoca le vecchie associazioni e archivia gli eventi futuri. Prima di procedere ferma gli agent e il cron della vecchia installazione: una cache offline potrebbe continuare a operare.</p>
<label>Archivio cifrato<input name="backup_file" type="file" accept=".scbackup,application/octet-stream"></label>
<label>Passphrase del backup<input name="backup_pass" type="password" maxlength="256" autocomplete="off"></label>
<label class="check"><input type="checkbox" name="confirm_restore" value="1"> Confermo nuova installazione, database vuoto e riassociazione manuale delle regie.</label>
<button name="action" value="restore" class="secondary" data-confirm="Ripristinare l’archivio nel nuovo database? Gli eventi non saranno riarmati automaticamente.">Ripristina backup</button>
</details></form>
<?php endif; ?>
</div><?php pageEnd(); ?>
