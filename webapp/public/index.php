<?php
declare(strict_types=1);
require dirname(__DIR__) . '/private/bootstrap.php';
require dirname(__DIR__) . '/private/view.php';
require dirname(__DIR__) . '/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/alerts.php';
require dirname(__DIR__).'/private/maintenance.php';
requireAccountsSchema();ensureObsSchema();
sessionInit($_SERVER['REQUEST_METHOD'] !== 'GET' || ($_GET['poll'] ?? '') !== '1');
$error = '';
$flash = (string)($_SESSION['flash'] ?? ''); unset($_SESSION['flash']);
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
        if ($label === '' || strlen($label) > 100 || !preg_match('//u',$label)) { $_SESSION['pair_error']='Nome regia non valido (massimo 100 byte).';redirect('system_setup.php?tab=regie'); }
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
            $_SESSION['pair_code'] = $code; redirect('system_setup.php?tab=regie');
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
                q('UPDATE sc_multiview_frames SET enabled=0,payload=NULL,updated_at=NULL WHERE agent_id=?',[$id]);
            } elseif ($action === 'cancel' && preg_match('/^[0-9]{1,18}$/D',$id)) {
                if (q('UPDATE sc_pairings SET canceled_at=UTC_TIMESTAMP() WHERE id=? AND consumed_at IS NULL AND canceled_at IS NULL', [$id])->rowCount())
                    audit('user:' . $user['id'], 'pair.canceled', $id);
            } else { throw new InvalidArgumentException('ID non valido'); }
            $db->commit();
        } catch (Throwable $ex) { if ($db->inTransaction()) $db->rollBack(); throw $ex; }
        $_SESSION['flash'] = $action === 'revoke' ? 'Credenziale della regia revocata.' : 'Codice annullato.'; redirect($action==='cancel'?'system_setup.php?tab=regie':'index.php');
    } elseif(in_array($action,['audit_retention','audit_cleanup'],true)){
        if(!isAdmin($user)){http_response_code(403);exit('Accesso amministratore richiesto.');}
        ensureMaintenanceSchema();
        try{
            $days=scheduleInt(field('days'),0,365,'Giorni');
            if(!in_array($days,AUDIT_RETENTIONS,true))throw new DomainException('Conservazione non valida.');
            if($action==='audit_cleanup'&&!rate('audit-cleanup:'.$user['id'],12))throw new DomainException('Troppe richieste: attendi al prossimo intervallo.');
            $db->beginTransaction();accountLock();$actor=lockActor($user);
            if(!isAdmin($actor))throw new DomainException('Accesso amministratore richiesto.');
            if($action==='audit_retention'){
                maintenanceRetention($days);audit('user:'.$actor['id'],'audit.retention',(string)$days);
                $_SESSION['flash']='Conservazione registro aggiornata.';
            }else{
                if(!verifyFactor($actor,field('current_password'),field('current_otp')))throw new DomainException('Password o nuovo codice MFA non validi.');
                audit('user:'.$actor['id'],'audit.cleanup_authorized',(string)$days);
            }
            $db->commit();
            if($action==='audit_cleanup'){
                $n=auditCleanup(time(),$days,'user:'.$user['id']);
                $_SESSION['flash']=$n.' righe eliminate dal registro. L’operazione è registrata; ripeti se necessario.';
            }
            redirect('index.php?view=audit');
        }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();$_GET['view']='audit';}
    } else { http_response_code(400); exit('Azione non valida.'); }
}
if (!$user) {
    pageStart('Accesso'); ?>
    <div class="panel auth-panel"><p class="eyebrow">Console di gestione</p><h1>Accedi a StreamControl</h1>
    <?php if(isset($_SESSION['restored_notice'])){notice((string)$_SESSION['restored_notice'],'success');unset($_SESSION['restored_notice']);} ?>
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
if ($view === 'audit'): ensureMaintenanceSchema();$ms=maintenanceSettings();$auditCount=(int)q('SELECT COUNT(*) FROM sc_audit')->fetchColumn(); ?>
<div class="heading"><div><p class="eyebrow">Sicurezza</p><h1>Registro attività</h1><p>Ultime 100 operazioni amministrative e di associazione.</p></div><a class="button secondary" href="index.php">Torna alle regie</a></div>
<?php notice($error);notice($flash,'success'); ?>
<div class="setup-columns setup-next">
<section class="panel"><h2>Conservazione automatica</h2><p><?= e($auditCount) ?> righe nel registro · Ultima pulizia: <?= $ms['last_cleanup']?e(scheduleDate((int)$ms['last_cleanup'])):'Mai' ?></p>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="audit_retention"><label>Conserva<select name="days"><?php foreach(AUDIT_RETENTIONS as $v): ?><option value="<?= $v ?>" <?= (int)$ms['audit_days']===$v?'selected':'' ?>><?= $v?$v.' giorni':'Senza limite (disabilita pulizia automatica)' ?></option><?php endforeach; ?></select></label><button>Salva conservazione</button></form>
<p class="hint">Il cron esistente elimina al massimo 1000 registrazioni per passaggio. Esiti del palinsesto e storico telemetria non vengono eliminati.</p></section>
<section class="panel"><h2>Pulizia manuale registro</h2><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="audit_cleanup"><label>Elimina<select name="days"><?php foreach(AUDIT_RETENTIONS as $v): ?><option value="<?= $v ?>"><?= $v?'Più vecchi di '.$v.' giorni':'Tutto il registro' ?></option><?php endforeach; ?></select></label><?php reauthFields(); ?><button class="danger" data-confirm="Eliminare definitivamente fino a 1000 righe del registro secondo la selezione?">Pulisci registro</button></form><p class="hint">La pulizia è tracciata e non tocca i dati operativi; i cambi override registrati unicamente nel log non saranno più visibili nello storico.</p></section>
</div>
<div class="panel table-wrap setup-next"><table><thead><tr><th>Data e ora</th><th>Attore</th><th>Operazione</th><th>Riferimento</th></tr></thead><tbody>
<?php foreach(q('SELECT * FROM sc_audit ORDER BY id DESC LIMIT 100')->fetchAll() as $item): ?><tr><td><?= e(localDate($item['created_at'])) ?></td><td><?= e($item['actor']) ?></td><td><?= e($item['action']) ?></td><td class="mono"><?= e($item['subject']) ?></td></tr><?php endforeach; ?>
</tbody></table></div>
<?php else:
ensureScheduleSchema();$alertSummary=null;
try{ensureAlertsSchema();$alertSummary=alSummary(time());}
catch(Throwable $e){error_log('StreamControl alerts dashboard: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
$activeOverrides=[];foreach(q("SELECT agent_id,current_json FROM sc_override_state WHERE current_json IS NOT NULL")->fetchAll() as $o)if($v=overrideDecode($o['current_json']))$activeOverrides[$o['agent_id']]=$v;
$nextEvents=[];
foreach(q('SELECT id,agent_id,title,start_at,prepare_at FROM sc_schedule_events WHERE canceled=0 AND close_at>=? ORDER BY prepare_at,id',[time()])->fetchAll() as $ev)
    if(!isset($nextEvents[$ev['agent_id']]))$nextEvents[$ev['agent_id']]=$ev;
$agents = q('SELECT a.id,a.label,a.hostname,a.agent_version,a.last_seen,a.revoked_at,s.state AS obs_state,s.updated_at AS obs_updated_at,d.payload AS obs_payload,d.updated_at AS details_updated_at FROM sc_agents a LEFT JOIN sc_obs_status s ON s.agent_id=a.id LEFT JOIN sc_obs_details d ON d.agent_id=a.id ORDER BY a.revoked_at IS NOT NULL,a.label,a.id')->fetchAll();

$labels = ['online'=>'Online','stale'=>'Ritardo','offline'=>'Offline','waiting'=>'Attesa','revoked'=>'Revocata'];
$counts = array_fill_keys(array_keys($labels), 0);
foreach($agents as &$agent) { $agent['status'] = statusOf($agent['last_seen'],$agent['revoked_at'],time()); $counts[$agent['status']]++; } unset($agent);
?>
<div class="heading"><div><p class="eyebrow">Centro operativo</p><h1>Regie di streaming</h1><p>Stato delle postazioni associate · <?= e(localDate(gmdate('Y-m-d H:i:s'))) ?></p></div><a class="button secondary" href="index.php">Aggiorna</a></div>
<?php notice($error); notice($flash,'success'); ?>
<?php if($alertSummary!==null): ?><div class="panel alert-dashboard"><div><strong>Allarmi</strong><small><?= $alertSummary['last_scan']?e('Ultimo controllo '.scheduleDate((int)$alertSummary['last_scan'])):'In attesa del primo controllo' ?></small></div><div class="page-actions">
<span class="badge <?= $alertSummary['critical']?'offline':'online' ?>"><?= e($alertSummary['critical']) ?> critici</span><span class="badge <?= $alertSummary['open']-$alertSummary['critical']?'stale':'online' ?>"><?= e($alertSummary['open']-$alertSummary['critical']) ?> avvisi</span>
<?php if($alertSummary['late']): ?><span class="badge offline">Cron in ritardo</span><?php endif; ?>
<a class="button secondary" href="alerts.php">Centro allarmi</a></div></div><?php else: ?><p class="notice error">Monitoraggio allarmi non disponibile. Verifica permessi database e log PHP; la gestione delle regie resta disponibile.</p><?php endif; ?>
<section class="metrics" aria-label="Riepilogo regie">
<?php foreach(['online','stale','offline','revoked'] as $s): ?>
<div class="panel metric"><span class="badge <?= e($s) ?>"><?= e($labels[$s]) ?></span><strong><?= e($counts[$s]) ?></strong><span>postazioni</span></div>
<?php endforeach; ?></section>
<div><section class="panel">
<div class="section-head"><h2>Postazioni</h2><span class="muted"><?= count($agents) ?> registrate</span></div>
<?php if (!$agents): ?><div class="empty"><div class="empty-icon">▣</div><h3>Nessuna regia associata</h3><p>Genera un codice e inseriscilo nell’agent installato sul PC di streaming.</p></div>
<?php else: ?><div class="table-wrap"><table><thead><tr><th>Regia</th><th>Stato agent</th><th>OBS / streaming</th><th>Rete ↑ / ↓</th><th>Ultimo contatto</th><th>Versione</th><th></th></tr></thead><tbody>
<?php foreach($agents as $a):
$obsRecent=!$a['revoked_at']&&$a['obs_updated_at']&&strtotime($a['obs_updated_at'].' UTC')>=time()-35;
$d=$obsRecent?obsDecodeDetails(['payload'=>$a['obs_payload'],'updated_at'=>$a['details_updated_at']]):null;
$health=obsHealth($obsRecent?$a['obs_state']:'unknown',$d);
?><tr><td><strong><?= e($a['label']) ?></strong><small><?= e($a['hostname']) ?></small>
<?php if(!$a['revoked_at']&&isset($activeOverrides[$a['id']])): $ov=$activeOverrides[$a['id']]; ?><small><a class="badge stale" href="override.php?event=<?= e($ov['event_id']) ?>">OVERRIDE · <?= e(OVERRIDE_MODES[$ov['mode']]) ?></a></small><?php endif; ?>
<?php if(!$a['revoked_at']&&isset($nextEvents[$a['id']])): $next=$nextEvents[$a['id']]; ?><small><a href="palinsesto.php?regia=<?= e($a['id']) ?>&amp;from=<?= e(scheduleDate((int)$next['start_at'],'Y-m-d')) ?>"><?= e($next['title']) ?> · <?= e(scheduleDate((int)$next['start_at'])) ?></a></small><?php endif; ?></td>
<td><span class="badge <?= e($a['status']) ?>"><?= e($labels[$a['status']]) ?></span></td><td><a href="obs.php?agent=<?= e($a['id']) ?>"><?= $obsRecent?e(OBS_STATES[$a['obs_state']]??'Sconosciuto'):'Non verificato' ?></a>
<?php if($d&&$d['profile']!==null): ?><small><?= e($d['profile']) ?></small><?php endif; ?>
<?php if(!$a['revoked_at']): ?><small><a href="switcher.php?agent=<?= e($a['id']) ?>">Regia live</a></small><?php endif; ?>
<?php if($obsRecent&&$a['obs_state']==='streaming'): ?><small><span class="badge <?= e($health[1]) ?>"><?= e($health[0]) ?></span> <?= e(obsRate($d,'stream_kbps')) ?></small><?php endif; ?></td>
<td><small>↑ <?= e(obsRate($d,'up_kbps')) ?></small><small>↓ <?= e(obsRate($d,'down_kbps')) ?></small></td><td><?= e(localDate($a['last_seen'])) ?></td><td><?= e($a['agent_version']) ?></td>
<td><?php if (!$a['revoked_at'] && canManageRegies($user)): ?><form method="post" class="inline"><?= csrfField() ?><input type="hidden" name="action" value="revoke"><input type="hidden" name="id" value="<?= e($a['id']) ?>"><button class="danger" type="submit">Revoca</button></form><?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div><?php endif; ?>
<?php if (!canManageRegies($user)): ?><p class="hint">Accesso in consultazione. Le operazioni sono riservate agli operatori e agli amministratori.</p><?php endif; ?>
<p class="hint">Online: contatto negli ultimi 75 s · Ritardo: 76–180 s · Offline: oltre 180 s. Lo stato OBS è separato dallo stato dell’agent; non certifica la diretta su YouTube.</p></section>
</div>
<?php endif; pageEnd(); ?>
