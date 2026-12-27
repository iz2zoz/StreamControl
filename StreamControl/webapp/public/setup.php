<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/view.php';
sessionInit();
if (empty($cfg['setup_enabled'])) { http_response_code(404); exit('Installazione disabilitata.'); }
$lock = 'sc_setup_' . substr(hash('sha256', $cfg['db_name']), 0, 40);
function schemaExists(): bool {
    return (int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_users'")->fetchColumn() === 1;
}
function hasUser(): bool { return schemaExists() && (int)q('SELECT COUNT(*) FROM sc_users')->fetchColumn() > 0; }
if (hasUser()) { http_response_code(404); exit('Installazione già completata. Disabilitare setup nel config.'); }
$error = ''; $recovery = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf();
    $action = field('action');
    if ($action === 'unlock') {
        if (!hash_equals((string)$cfg['setup_key'], field('setup_key'))) {
            usleep(300000); $error = 'Chiave di installazione non valida.';
        } else {
            if (!(int)q('SELECT GET_LOCK(?,5)', [$lock])->fetchColumn()) { http_response_code(503); exit('Installazione occupata; riprovare.'); }
            try {
                if (hasUser()) { http_response_code(409); exit('Installazione già completata.'); }
                $sql = file_get_contents(dirname(__DIR__) . '/private/schema.sql');
                foreach (explode(';', $sql) as $statement) { if (trim($statement) !== '') $db->exec($statement); }
                session_regenerate_id(true);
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
                $db->beginTransaction();
                try {
                    q('INSERT INTO sc_users(email,password_hash,totp_secret,last_totp,created_at) VALUES(?,?,?,?,UTC_TIMESTAMP())',
                      [$email, makePassword($pass), seal($secret, $key), $matched]);
                    $uid = $db->lastInsertId();
                    for ($i=0; $i<10; $i++) {
                        $code = randomToken(16); $recovery[] = implode('-', str_split($code,8));
                        q('INSERT INTO sc_recovery(user_id,code_hash) VALUES(?,?)', [$uid, tokenHash($code)]);
                    }
                    audit('user:' . $uid, 'setup.completed');
                    $db->commit();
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
<p class="eyebrow">Configurazione iniziale</p><h1>Installa StreamControl</h1>
<?php notice($error); ?>
<?php if ($recovery): ?>
<h2>Conserva i codici di recupero</h2><p>Questi codici vengono mostrati una sola volta. Ognuno può sostituire il TOTP in un singolo accesso, sempre insieme alla password.</p>
<pre class="secret"><?= e(implode("\n",$recovery)) ?></pre>
<p>Imposta <code>setup_enabled</code> a <code>false</code> nel file config.php, rimuovi la chiave di installazione e attendi un nuovo codice TOTP prima di accedere.</p>
<a class="button" href="index.php">Vai al login</a>
<?php elseif (!$pending): ?>
<p>Inserisci la chiave di installazione impostata nel file di configurazione. Il database deve essere dedicato a StreamControl.</p>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="unlock">
<label>Chiave di installazione<input name="setup_key" type="password" maxlength="64" required autocomplete="off"></label>
<button>Verifica e inizializza database</button></form>
<?php else: ?>
<p>Crea il primo amministratore e associa un'app di autenticazione TOTP. Scegli l'inserimento manuale della chiave, tipo temporale, 6 cifre, SHA-1, intervallo 30 secondi.</p>
<pre class="secret"><?= e($_SESSION['setup']['secret']) ?></pre>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="create">
<label>Email<input name="email" type="email" maxlength="254" required autocomplete="username"></label>
<label>Password (almeno 14 caratteri ASCII consigliati)<input name="password" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label>
<label>Conferma password<input name="confirm" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label>
<label>Codice TOTP<input name="otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label>
<button>Crea amministratore</button></form>
<?php endif; ?>
</div><?php pageEnd(); ?>
