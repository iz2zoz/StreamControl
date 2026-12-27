<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/view.php';
require dirname(__DIR__) . '/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
requireAccountsSchema();ensureObsSchema();
sessionInit($_SERVER['REQUEST_METHOD'] !== 'GET' || ($_GET['poll'] ?? '') !== '1');
$error = '';
$flash = (string)($_SESSION['flash'] ?? ''); unset($_SESSION['flash']);
$pairCode = (string)($_SESSION['pair_code'] ?? ''); unset($_SESSION['pair_code']);
$user = currentUser();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf(); $action = field('action');
    if ($action === 'login' && !$user) {
        $email = strtolower(trim(field('email'))); $password = field('password'); $otp = trim(field('otp'));
        $ipOk = rate('login-ip:' . ip(), 25); $accountOk = rate('login-account:' . substr($email,0,254), 10);
        if (!$ipOk || !$accountOk) { http_response_code(429); $error = 'Troppi tentativi. Attendere alcuni minuti.'; }
        else {
            $candidate = strlen($email) <= 254 ? q('SELECT * FROM sc_users WHERE email=? AND enabled=1 AND reset_required=0', [$email])->fetch() : false;
            $passwordOk = strlen($password) <= 72 && !str_contains($password, "\0")
                && password_verify($password, $candidate ? $candidate['password_hash'] : '$2y$12$4PqbkEQBEBNYIOufC89Vh.IHzGfZBN9PLBllOIKcxIQgS3OIwhI5q');
            $success = false; $recovered = false; $loginVersion = null;
            if ($candidate && $passwordOk) {
                $db->beginTransaction();
                try {
                    $locked = q('SELECT * FROM sc_users WHERE id=? AND enabled=1 AND reset_required=0 FOR UPDATE', [$candidate['id']])->fetch();
                    if ($locked && roleValid($locked['role']) && hash_equals($candidate['password_hash'],$locked['password_hash'])) {
                        $loginVersion = (string)$locked['auth_version'];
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
                $_SESSION = ['uid'=>$candidate['id'], 'auth_version'=>$loginVersion, 'login'=>time(), 'seen'=>time(), 'csrf'=>randomToken()];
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
        if (!canManageRegies($user)) { http_response_code(403); exit('Operazione non autorizzata.'); }
        $label = trim(field('label'));
        if ($label === '' || strlen($label) > 100 || !preg_match('//u',$label)) $error = 'Nome regia non valido (massimo 100 byte).';
        else {
            $code = randomToken();
            $db->beginTransaction();
            try {
                $actor=lockActor($user);
                if(!canManageRegies($actor)) throw new DomainException('Operazione non autorizzata.');
                q('INSERT INTO sc_pairings(label,code_hash,created_by,expires_at) VALUES(?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))', [$label,tokenHash($code),$user['id']]);
                audit('user:' . $user['id'], 'pair.created', (string)$db->lastInsertId());
                $db->commit();
            } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
            $_SESSION['pair_code'] = $code; redirect();
        }
    } elseif ($action === 'revoke' || $action === 'cancel') {
        if (!canManageRegies($user)) { http_response_code(403); exit('Operazione non autorizzata.'); }
        $id = field('id'); $db->beginTransaction();
        try {
            $actor=lockActor($user);
            if(!canManageRegies($actor)) throw new DomainException('Operazione non autorizzata.');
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
    <p class="muted"><a href="enroll.php">Hai un codice di invito o di reset?</a> · <a href="recover.php">Recupero amministratore</a></p>
    </div><?php pageEnd(); exit;
}
$view = ($_GET['view'] ?? '') === 'audit' ? 'audit' : 'dashboard';
if ($view==='audit' && !isAdmin($user)) { http_response_code(403); exit('Registro riservato agli amministratori.'); }
pageStart($view === 'audit' ? 'Registro' : 'Regie', true);
if ($view === 'audit'): ?>
<div class="heading"><div><p class="eyebrow">Sicurezza</p><h1>Registro attività</h1><p>Ultime 100 operazioni amministrative e di associazione.</p></div><a class="button secondary" href="index.php">Torna alle regie</a></div>
<div class="panel table-wrap"><table><thead><tr><th>Data e ora</th><th>Attore</th><th>Operazione</th><th>Riferimento</th></tr></thead><tbody>
<?php foreach(q('SELECT * FROM sc_audit ORDER BY id DESC LIMIT 100')->fetchAll() as $item): ?><tr><td><?= e(localDate($item['created_at'])) ?></td><td><?= e($item['actor']) ?></td><td><?= e($item['action']) ?></td><td class="mono"><?= e($item['subject']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else:
$agents = q('SELECT a.id,a.label,a.hostname,a.agent_version,a.last_seen,a.revoked_at,s.state AS obs_state,s.updated_at AS obs_updated_at,d.payload AS obs_payload,d.updated_at AS details_updated_at FROM sc_agents a LEFT JOIN sc_obs_status s ON s.agent_id=a.id LEFT JOIN sc_obs_details d ON d.agent_id=a.id ORDER BY a.revoked_at IS NOT NULL,a.label,a.id')->fetchAll();
$pairings = canManageRegies($user) ? q('SELECT id,label,expires_at FROM sc_pairings WHERE expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL AND canceled_at IS NULL ORDER BY id DESC LIMIT 100')->fetchAll() : [];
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
<?php else: ?><div class="table-wrap"><table><thead><tr><th>Regia</th><th>Stato agent</th><th>OBS / streaming</th><th>Rete ↑ / ↓</th><th>Ultimo contatto</th><th>Versione</th><th></th></tr></thead><tbody>
<?php foreach($agents as $a):
$obsRecent=!$a['revoked_at']&&$a['obs_updated_at']&&strtotime($a['obs_updated_at'].' UTC')>=time()-35;
$d=$obsRecent?obsDecodeDetails(['payload'=>$a['obs_payload'],'updated_at'=>$a['details_updated_at']]):null;
$health=obsHealth($obsRecent?$a['obs_state']:'unknown',$d);
?><tr><td><strong><?= e($a['label']) ?></strong><small><?= e($a['hostname']) ?></small></td>
<td><span class="badge <?= e($a['status']) ?>"><?= e($labels[$a['status']]) ?></span></td><td><a href="obs.php?agent=<?= e($a['id']) ?>"><?= $obsRecent?e(OBS_STATES[$a['obs_state']]??'Sconosciuto'):'Non verificato' ?></a>
<?php if($d&&$d['profile']!==null): ?><small><?= e($d['profile']) ?></small><?php endif; ?>
<?php if($obsRecent&&$a['obs_state']==='streaming'): ?><small><span class="badge <?= e($health[1]) ?>"><?= e($health[0]) ?></span> <?= e(obsRate($d,'stream_kbps')) ?></small><?php endif; ?></td>
<td><small>↑ <?= e(obsRate($d,'up_kbps')) ?></small><small>↓ <?= e(obsRate($d,'down_kbps')) ?></small></td><td><?= e(localDate($a['last_seen'])) ?></td><td><?= e($a['agent_version']) ?></td>
<td><?php if (!$a['revoked_at'] && canManageRegies($user)): ?><form method="post" class="inline"><?= csrfField() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= e($a['id']) ?>"><button class="danger" type="submit">Revoca</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<p class="hint">Online: contatto negli ultimi 75 s · Ritardo: 76–180 s · Offline: oltre 180 s. Lo stato OBS è separato dallo stato dell’agent; non certifica la diretta su YouTube.</p></section>
<?php if (canManageRegies($user)): ?><aside class="panel"><h2>Associa regia</h2><p>Prepara un codice per una nuova postazione Windows.</p><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="pair"><label>Nome postazione<input name="label" placeholder="Regia principale" maxlength="100" required></label><button>Genera codice</button></form>
<?php if ($pairings): ?><div class="section-head pending"><h3>Codici in attesa</h3></div><?php foreach($pairings as $p): ?><div class="pending-row"><div><strong><?= e($p['label']) ?></strong><small>Scade <?= e(localDate($p['expires_at'])) ?></small></div><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="ghost">Annulla</button></form></div><?php endforeach; ?><?php endif; ?>
</aside><?php else: ?><aside class="panel"><h2>Accesso in consultazione</h2><p>Puoi consultare lo stato delle regie. Le operazioni di configurazione sono riservate agli operatori e agli amministratori.</p></aside><?php endif; ?></div>
<?php endif; pageEnd(); ?>
