<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/view.php';
require dirname(__DIR__) . '/private/config_writer.php';
require dirname(__DIR__) . '/private/accounts.php';
sessionInit();
if (empty($cfg['setup_enabled'])) { http_response_code(404); exit('Installazione disabilitata.'); }
$lock = 'sc_setup_' . substr(hash('sha256', $cfg['db_name']), 0, 40);
function schemaExists(): bool {
    return (int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_users'")->fetchColumn() === 1;
}
function hasUser(): bool { return schemaExists() && (int)q('SELECT COUNT(*) FROM sc_users')->fetchColumn() > 0; }
if (hasUser()) { http_response_code(404); exit('Installazione già completata. Disabilitare setup nel config.'); }
$error = ''; $recovery = []; $configLocked = false;
$wizardAllowed = (int)($_SESSION['wizard_setup_until'] ?? 0) >= time() &&
    is_string($_SESSION['wizard_setup_key'] ?? null) && hash_equals($cfg['setup_key'],$_SESSION['wizard_setup_key']);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf();
    $action = field('action');
    if ($action === 'unlock') {
        if (!$wizardAllowed && !hash_equals((string)$cfg['setup_key'], field('setup_key'))) {
            usleep(300000); $error = 'Chiave di installazione non valida.';
        } else {
            if (!(int)q('SELECT GET_LOCK(?,5)', [$lock])->fetchColumn()) { http_response_code(503); exit('Installazione occupata; riprovare.'); }
            try {
                if (hasUser()) { http_response_code(409); exit('Installazione già completata.'); }
                $sql = file_get_contents(dirname(__DIR__) . '/private/schema.sql');
                foreach (explode(';', $sql) as $statement) { if (trim($statement) !== '') $db->exec($statement); }
                ensureAccountsSchema();
                session_regenerate_id(true);
                unset($_SESSION['wizard_setup_key'],$_SESSION['wizard_setup_until']);
                $_SESSION['setup'] = ['expires' => time()+900, 'secret' => b32encode(random_bytes(20))];
                $_SESSION['csrf'] = randomToken();
            } finally { q('SELECT RELEASE_LOCK(?)', [$lock]); }
            redirect('setup.php');
        }
    } elseif ($action === 'create' && (int)($_SESSION['setup']['expires'] ?? 0) >= time()) {
        $email = strtolower(trim(field('email')));
        $pass = field('password');
        $secret = $_SESSION['setup']['secret'];
        if (!rate('setup:' . ip(), 12)) { http_response_code(429); $error = 'Troppi tentativi. Attendere alcuni minuti.'; }
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) $error = 'Indirizzo email non valido.';
        elseif (!passwordPolicy($pass) || !hash_equals($pass, field('confirm'))) $error = 'Password da 14 a 72 byte, e conferma identica.';
        elseif (($matched = totpMatch($secret, field('otp'), time())) === null) $error = 'Codice TOTP non valido. Controllare l’orologio dell’app.';
        else {
            if (!(int)q('SELECT GET_LOCK(?,5)', [$lock])->fetchColumn()) { http_response_code(503); exit('Installazione occupata; riprovare.'); }
            try {
                if (hasUser()) { http_response_code(409); exit('Installazione già completata.'); }
                ensureAccountsSchema();
                $db->beginTransaction();
                try {
                    q('INSERT INTO sc_users(email,password_hash,totp_secret,last_totp,role,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',
                      [$email, makePassword($pass), seal($secret, $key), $matched, 'admin']);
                    $uid = $db->lastInsertId();
                    for ($i=0; $i<10; $i++) {
                        $code = randomToken(16); $recovery[] = implode('-', str_split($code,8));
                        q('INSERT INTO sc_recovery(user_id,code_hash) VALUES(?,?)', [$uid, tokenHash($code)]);
                    }
                    audit('user:' . $uid, 'setup.completed');
                    $db->commit();
                    if (!empty($cfg['installed_via_wizard'])) {
                        try {
                            $final = $cfg; $final['setup_enabled'] = false; $final['setup_key'] = '';
                            writeConfig($final,true); $configLocked = true;
                        } catch (Throwable $ex) {
                            // Database now contains an administrator, so setup
                            // is blocked even if the optional hardening write fails.
                            error_log('StreamControl: automatic setup disable failed');
                        }
                    }
                    $_SESSION = []; session_regenerate_id(true); $_SESSION['csrf'] = randomToken();
                } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
            } finally { q('SELECT RELEASE_LOCK(?)', [$lock]); }
        }
    } else { $error = 'Sessione di installazione scaduta. Ripetere l’autorizzazione.'; unset($_SESSION['setup']); }
}
$pending = (int)($_SESSION['setup']['expires'] ?? 0) >= time();
pageStart('Installazione');
?>
<div class="panel auth-panel">
<p class="eyebrow">Configurazione iniziale · MFA</p><h1>Installa StreamControl</h1>
<?php notice($error); ?>
<?php if ($recovery): ?>
<h2>Conserva i codici di recupero</h2><p>Questi codici vengono mostrati una sola volta. Ognuno può sostituire il TOTP in un singolo accesso, sempre insieme alla password.</p>
<pre class="secret"><?= e(implode("\n",$recovery)) ?></pre>
<?php if ($configLocked): ?><p>Installazione conclusa. L’installer è disabilitato automaticamente. Conserva una copia cifrata del config privato e attendi un nuovo codice TOTP prima di accedere.</p><?php else: ?><p>Imposta <code>setup_enabled</code> a <code>false</code> nel file config.php, rimuovi la chiave di installazione e attendi un nuovo codice TOTP prima di accedere.</p><?php endif; ?>
<a class="button" href="index.php">Vai al login</a>
<?php elseif (!$pending): ?>
<p><?= $wizardAllowed ? "Database verificato e configurazione salvata. Prosegui con la creazione dell’amministratore." : "Inserisci la chiave di installazione impostata nel file di configurazione. Il database deve essere dedicato a StreamControl." ?></p>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="unlock">
<?php if (!$wizardAllowed): ?><label>Chiave di installazione<input name="setup_key" type="password" maxlength="64" required autocomplete="off"></label><?php endif; ?>
<button>Verifica e inizializza database</button></form>
<?php else: ?>
<p>Crea il primo amministratore. Inquadra il QR con la tua app di autenticazione TOTP (Microsoft Authenticator, Google Authenticator o equivalente). Se possibile compila prima l’email, così il nome dell’account nel QR sarà corretto.</p>
<div class="qr-panel"><canvas id="totp-qr" width="270" height="270" aria-label="QR di associazione TOTP"></canvas><p id="qr-message" class="muted" role="status">Il QR viene generato localmente nel browser.</p></div>
<p class="muted">In alternativa, usa la chiave qui sotto: temporale, 6 cifre, SHA-1, intervallo 30 secondi.</p>
<pre class="secret"><?= e($_SESSION['setup']['secret']) ?></pre>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="create">
<label>Email<input name="email" type="email" maxlength="254" required autocomplete="username"></label>
<label>Password (almeno 14 caratteri ASCII consigliati)<input name="password" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label>
<label>Conferma password<input name="confirm" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label>
<label>Codice TOTP<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label>
<button>Crea amministratore</button></form>
<?php endif; ?>
<?php if ($pending && !$recovery): ?><script src="assets/totp-qr.js" defer></script><?php endif; ?>
</div><?php pageEnd(); ?>
