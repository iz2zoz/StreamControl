<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/view.php';
sessionInit($_SERVER['REQUEST_METHOD'] !== 'GET' || ($_GET['poll'] ?? '') !== '1');
$error = '';
$flash = (string)($_SESSION['flash'] ?? ''); unset($_SESSION['flash']);
$pairCode = (string)($_SESSION['pair_code'] ?? ''); unset($_SESSION['pair_code']);
$user = null;
if (isset($_SESSION['uid'])) {
    $user = q('SELECT id,email FROM sc_users WHERE id=? AND enabled=1', [$_SESSION['uid']])->fetch() ?: null;
    if (!$user) { $_SESSION = []; session_regenerate_id(true); redirect(); }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf(); $action = field('action');
    if ($action === 'login' && !$user) {
        $email = strtolower(trim(field('email'))); $password = field('password'); $otp = trim(field('otp'));
        $ipOk = rate('login-ip:' . ip(), 25); $accountOk = rate('login-account:' . substr($email,0,254), 10);
        if (!$ipOk || !$accountOk) { http_response_code(429); $error = 'Troppi tentativi. Attendere alcuni minuti.'; }
        else {
            $candidate = strlen($email) <= 254 ? q('SELECT * FROM sc_users WHERE email=? AND enabled=1', [$email])->fetch() : false;
            $passwordOk = strlen($password) <= 72 && !str_contains($password, "\0")
                && password_verify($password, $candidate ? $candidate['password_hash'] : '$2y$12$4PqbkEQBEBNYIOufC89Vh.IHzGfZBN9PLBllOIKcxIQgS3OIwhI5q');
            $success = false; $recovered = false;
            if ($candidate && $passwordOk) {
                $db->beginTransaction();
                try {
                    $locked = q('SELECT * FROM sc_users WHERE id=? AND enabled=1 FOR UPDATE', [$candidate['id']])->fetch();
                    if ($locked && hash_equals($candidate['password_hash'],$locked['password_hash'])) {
                        $counter = totpMatch(unseal($locked['totp_secret'], $key), $otp, time(), (int)$locked['last_totp']);
                        if ($counter !== null) {
                            q('UPDATE sc_users SET last_totp=? WHERE id=?', [$counter,$locked['id']]); $success = true;
                        } else {
                            $normalized = strtolower(str_replace('-', '', $otp));
                            if (preg_match('/^[0-9a-f]{32}$/D', $normalized)) {
                                $n = q('UPDATE sc_recovery SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND code_hash=? AND used_at IS NULL',
                                    [$locked['id'], tokenHash($normalized)])->rowCount();
                                $success = $recovered = ($n === 1);
                            }
                        }
                    }
                    if ($success) audit('user:' . $candidate['id'], $recovered ? 'login.recovery' : 'login.success');
                    $db->commit();
                } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
            }
            if ($success) {
                session_regenerate_id(true);
                $_SESSION = ['uid'=>$candidate['id'], 'login'=>time(), 'seen'=>time(), 'csrf'=>randomToken()];
                if ($recovered) $_SESSION['flash'] = 'Accesso con codice di recupero. Il codice non è più utilizzabile.';
                redirect();
            }
            audit('anonymous', 'login.failed');
            $error = 'Credenziali o secondo fattore non validi.';
        }
    } elseif (!$user) { http_response_code(403); exit('Accesso richiesto.'); }
    elseif ($action === 'logout') {
        $_SESSION = []; session_regenerate_id(true); session_destroy();
        $params = session_get_cookie_params();
        setcookie(session_name(), '', ['expires'=>time()-3600,'path'=>$params['path'],'secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
        redirect();
    } elseif ($action === 'pair') {
        $label = trim(field('label'));
        if ($label === '' || strlen($label) > 100 || !preg_match('//u',$label)) $error = 'Nome regia non valido (massimo 100 byte).';
        else {
            $code = randomToken();
            $db->beginTransaction();
            try {
                q('INSERT INTO sc_pairings(label,code_hash,created_by,expires_at) VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))', [$label,tokenHash($code),$user['id']]);
                audit('user:' . $user['id'], 'pair.created', (string)$db->lastInsertId());
                $db->commit();
            } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
            $_SESSION['pair_code'] = $code; redirect();
        }
    } elseif ($action === 'revoke' || $action === 'cancel') {
        $id = field('id'); $db->beginTransaction();
        try {
            if ($action === 'revoke' && preg_match('/^[0-9a-f]{32}$/D',$id)) {
                if (q('UPDATE sc_agents SET revoked_at=UTC_TIMESTAMP() WHERE id=? AND revoked_at IS NULL', [$id])->rowCount())
                    audit('user:' . $user['id'], 'agent.revoked', $id);
            } elseif ($action === 'cancel' && preg_match('/^[0-9]{1,18}$/D',$id)) {
                if (q('UPDATE sc_pairings SET canceled_at=UTC_TIMESTAMP() WHERE id=? AND consumed_at IS NULL AND canceled_at IS NULL', [$id])->rowCount())
                    audit('user:' . $user['id'], 'pair.canceled', $id);
            } else { throw new InvalidArgumentException('ID non valido'); }
            $db->commit();
        } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
        $_SESSION['flash'] = $action === 'revoke' ? 'Credenziale della regia revocata.' : 'Codice annullato.'; redirect();
    } else { http_response_code(400); exit('Azione non valida.'); }
}
if (!$user) {
    pageStart('Accesso'); ?>
    <div class="panel auth-panel"><p class="eyebrow">Console di gestione</p><h1>Accedi a StreamControl</h1>
    <p>Inserisci la password e il codice dell’app di autenticazione oppure un codice di recupero.</p>
    <?php notice($error); ?>
    <form method="post"><?= csrfField() ?><input type="hidden" name="action" value="login">
    <label>Email<input name="email" type="email" maxlength="254" required autocomplete="username"></label>
    <label>Password<input name="password" type="password" maxlength="72" required autocomplete="current-password"></label>
    <label>Codice di autenticazione<input name="otp" type="text" maxlength="40" required autocomplete="one-time-code" spellcheck="false"></label>
    <button>Accedi</button></form>
    <?php if (!empty($cfg['setup_enabled'])): ?><p class="muted"><a href="setup.php">Configurazione iniziale</a></p><?php endif; ?>
    </div><?php pageEnd(); exit;
}
$view = ($_GET['view'] ?? '') === 'audit' ? 'audit' : 'dashboard';
pageStart($view === 'audit' ? 'Registro' : 'Regie', true);
if ($view === 'audit'): ?>
<div class="heading"><div><p class="eyebrow">Sicurezza</p><h1>Registro attività</h1><p>Ultime 100 operazioni amministrative e di associazione.</p></div><a class="button secondary" href="index.php">Torna alle regie</a></div>
<div class="panel table-wrap"><table><thead><tr><th>Data e ora</th><th>Attore</th><th>Operazione</th><th>Riferimento</th></tr></thead><tbody>
<?php foreach(q('SELECT * FROM sc_audit ORDER BY id DESC LIMIT 100')->fetchAll() as $item): ?><tr><td><?= e(localDate($item['created_at'])) ?></td><td><?= e($item['actor']) ?></td><td><?= e($item['action']) ?></td><td class="mono"><?= e($item['subject']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else:
$agents = q('SELECT id,label,hostname,agent_version,last_seen,revoked_at FROM sc_agents ORDER BY revoked_at IS NOT NULL,label,id')->fetchAll();
$pairings = q('SELECT id,label,expires_at FROM sc_pairings WHERE expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL AND canceled_at IS NULL ORDER BY id DESC LIMIT 100')->fetchAll();
$labels = ['online'=>'Online','stale'=>'Ritardo','offline'=>'Offline','waiting'=>'Attesa','revoked'=>'Revocata'];
$counts = array_fill_keys(array_keys($labels), 0);
foreach($agents as &$agent) { $agent['status'] = statusOf($agent['last_seen'],$agent['revoked_at'],time()); $counts[$agent['status']]++; } unset($agent);
?>
<div class="heading"><div><p class="eyebrow">Centro operativo</p><h1>Regie di streaming</h1><p>Stato delle postazioni associate · <?= e(localDate(gmdate('Y-m-d H:i:s'))) ?></p></div><a class="button secondary" href="index.php">Aggiorna</a></div>
<?php notice($error); notice($flash,'success'); ?>
<?php if ($pairCode !== ''): ?>
<div class="panel pairing-result"><h2>Codice di associazione</h2><p>Valido per 10 minuti e utilizzabile una sola volta. Copialo nell’agent Windows; non sarà mostrato nuovamente dopo l'aggiornamento della pagina.</p>
<pre class="secret"><?= e($pairCode) ?></pre>
<p class="muted">Server: <strong><?= e(rtrim($cfg['base_url'],'/')) ?></strong></p></div>
<?php endif; ?>
<section class="metrics" aria-label="Riepilogo regie">
<?php foreach(['online','stale','offline','revoked'] as $s): ?>
<div class="panel metric"><span class="badge <?= e($s) ?>"><?= e($labels[$s]) ?></span><strong><?= e($counts[$s]) ?></strong><span>postazioni</span></div>
<?php endforeach; ?></section>
<div class="layout"><section class="panel">
<div class="section-head"><h2>Postazioni</h2><span class="muted"><?= count($agents) ?> registrate</span></div>
<?php if (!$agents): ?><div class="empty"><div class="empty-icon">▣</div><h3>Nessuna regia associata</h3><p>Genera un codice e inseriscilo nell’agent installato sul PC di streaming.</p></div>
<?php else: ?><div class="table-wrap"><table><thead><tr><th>Regia</th><th>Stato agent</th><th>Ultimo contatto</th><th>Versione</th><th></th></tr></thead><tbody>
<?php foreach($agents as $a): ?><tr><td><strong><?= e($a['label']) ?></strong><small><?= e($a['hostname']) ?></small></td>
<td><span class="badge <?= e($a['status']) ?>"><?= e($labels[$a['status']]) ?></span></td><td><?= e(localDate($a['last_seen'])) ?></td><td><?= e($a['agent_version']) ?></td>
<td><?php if (!$a['revoked_at']): ?><form method="post" class="inline"><?= csrfField() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= e($a['id']) ?>"><button class="danger" type="submit">Revoca</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<p class="hint">Online: contatto negli ultimi 75 s · Ritardo: 76–180 s · Offline: oltre 180 s. Non indica lo stato di OBS o della diretta.</p></section>
<aside class="panel"><h2>Associa regia</h2><p>Prepara un codice per una nuova postazione Windows.</p><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="pair"><label>Nome postazione<input name="label" placeholder="Regia principale" maxlength="100" required></label><button>Genera codice</button></form>
<?php if ($pairings): ?><div class="section-head pending"><h3>Codici in attesa</h3></div><?php foreach($pairings as $p): ?><div class="pending-row"><div><strong><?= e($p['label']) ?></strong><small>Scade <?= e(localDate($p['expires_at'])) ?></small></div><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="ghost">Annulla</button></form></div><?php endforeach; ?><?php endif; ?>
</aside></div>
<?php endif; pageEnd(); ?>
