<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema(); sessionInit(); $user=requireAdmin();
$error=''; $message=(string)($_SESSION['users_flash']??''); unset($_SESSION['users_flash']);
$issued=$_SESSION['issued_user_token']??null; unset($_SESSION['issued_user_token']);
$unlocked= (int)($_SESSION['admin_until']??0)>=time();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    csrf(); $action=field('action');
    if($action==='unlock'){
        if(!rate('admin-reauth:'.$user['id'],8)){http_response_code(429);$error='Troppi tentativi. Attendi alcuni minuti.';}
        else {
            $db->beginTransaction();
            try {
                accountLock(); $actor=lockActor($user);
                if(!isAdmin($actor)||!verifyFactor($actor,field('current_password'),field('current_otp'))) throw new DomainException('Password o secondo fattore non valido. Usa un nuovo codice TOTP.');
                audit('user:'.$user['id'],'users.unlock');
                $db->commit(); $_SESSION['admin_until']=time()+300; redirect('users.php');
            } catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
            catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
        }
    } elseif (!$unlocked) { http_response_code(403); $error='Conferma nuovamente le credenziali per modificare gli utenti.'; }
    else {
        $db->beginTransaction();
        try {
            accountLock(); $actor=lockActor($user);
            if(!isAdmin($actor)) throw new DomainException('Operazione non autorizzata.');
            $id=field('id'); $role=field('role'); $token=null; $tokenEmail=null; $purpose=null;
            if($action==='invite'){
                $email=canonicalEmail(field('email'));
                if(!validEmail($email)||!roleValid($role)) throw new DomainException('Email o ruolo non valido.');
                if(q('SELECT id FROM sc_users WHERE email=?',[$email])->fetchColumn()!==false) throw new DomainException('Utente già presente.');
                $token=issueUserToken('invite',$email,$role,null,(string)$user['id']);
                $tokenEmail=$email; $purpose='invite'; audit('user:'.$user['id'],'user.invited',(string)$db->lastInsertId());
            } elseif($action==='cancel_token'){
                if(!preg_match('/^[0-9]{1,18}$/D',$id))throw new DomainException('Riferimento non valido.');
                q('UPDATE sc_user_tokens SET canceled_at=UTC_TIMESTAMP() WHERE id=? AND used_at IS NULL AND canceled_at IS NULL',[$id]);
                audit('user:'.$user['id'],'user.token_canceled',$id);
            } else {
                if(!preg_match('/^[0-9]{1,18}$/D',$id))throw new DomainException('Riferimento non valido.');
                if((string)$user['id']===$id)throw new DomainException('Non puoi disabilitare, cambiare ruolo o resettare il tuo stesso account. Usa Il mio account.');
                $target=q('SELECT * FROM sc_users WHERE id=? FOR UPDATE',[$id])->fetch();
                if(!$target)throw new DomainException('Utente non trovato.');
                if($action==='role'){
                    if(!roleValid($role))throw new DomainException('Ruolo non valido.');
                    q('UPDATE sc_users SET role=?,auth_version=auth_version+1 WHERE id=?',[$role,$id]);
                    cancelActorPairings($id); revokeUserTokens($target['email']); audit('user:'.$user['id'],'user.role_changed',$id);
                } elseif($action==='disable'||$action==='enable'){
                    $enabled=$action==='enable'?1:0;
                    q('UPDATE sc_users SET enabled=?,auth_version=auth_version+1 WHERE id=?',[$enabled,$id]);
                    cancelActorPairings($id); revokeUserTokens($target['email']); audit('user:'.$user['id'],'user.'.$action,$id);
                } elseif($action==='reset'){
                    if(!$target['enabled']) throw new DomainException('Riabilita prima l’utente.');
                    $token=issueUserToken('reset',$target['email'],$target['role'],(string)$target['id'],(string)$user['id']);
                    $tokenEmail=$target['email']; $purpose='reset'; audit('user:'.$user['id'],'user.reset_issued',$id);
                } else throw new DomainException('Azione non valida.');
            }
            $db->commit();
            if($token!==null)$_SESSION['issued_user_token']=['code'=>$token,'email'=>$tokenEmail,'purpose'=>$purpose];
            $_SESSION['users_flash']='Operazione completata.'; redirect('users.php');
        } catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
        catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
    }
}
$users=q('SELECT id,email,role,enabled,reset_required,created_at FROM sc_users ORDER BY id')->fetchAll();
$tokens=q('SELECT id,email,purpose,role,expires_at FROM sc_user_tokens WHERE used_at IS NULL AND canceled_at IS NULL AND expires_at>UTC_TIMESTAMP() ORDER BY id DESC LIMIT 100')->fetchAll();
pageStart('Gestione utenti',true);
?>
<div class="heading"><div><h1>Gestione utenti</h1><p>Account, autorizzazioni e inviti di accesso</p></div><a class="button secondary" href="account.php">Il mio account</a></div>
<?php notice($error); notice($message,'success'); ?>
<?php if(is_array($issued)): ?><section class="panel pairing-result">
<h2><?= $issued['purpose']==='invite'?'Invito creato':'Reset creato' ?></h2>
<p>Comunica privatamente a <strong><?= e($issued['email']) ?></strong> questo codice monouso. Validità: <?= $issued['purpose']==='invite'?'24 ore':'1 ora' ?>. Non sarà mostrato nuovamente.</p>
<pre class="secret"><?= e($issued['code']) ?></pre><p>Pagina di attivazione: <strong><?= e(rtrim($cfg['base_url'],'/').'/enroll.php') ?></strong></p>
<?php if($issued['purpose']==='reset'): ?><p>Le vecchie credenziali e sessioni sono già bloccate. Se il codice scade, emettine un altro.</p><?php endif; ?>
</section><?php endif; ?>
<?php if(!$unlocked): ?><section class="panel setup-next"><h2>Conferma identità</h2><p>Per modificare gli account, conferma password e secondo fattore. Le operazioni restano sbloccate per 5 minuti.</p>
<form method="post" class="account-form"><?= csrfField() ?><input type="hidden" name="action" value="unlock"><?php reauthFields(); ?><button>Sblocca gestione</button></form></section><?php endif; ?>
<div class="layout setup-next">
<section class="panel"><div class="section-head"><h2>Utenti registrati</h2><span class="muted"><?= count($users) ?> account</span></div>
<div class="table-wrap"><table><thead><tr><th>Account</th><th>Ruolo</th><th>Stato</th><th>Azioni</th></tr></thead><tbody>
<?php foreach($users as $u): ?><tr><td><strong><?= e($u['email']) ?></strong><?php if((string)$u['id']===(string)$user['id']): ?><small>Tu</small><?php endif; ?></td><td><?= e(SC_ROLES[$u['role']]??'Non valido') ?></td>
<td><span class="badge <?= !$u['enabled']?'revoked':($u['reset_required']?'stale':'online') ?>"><?= !$u['enabled']?'Disabilitato':($u['reset_required']?'Reset richiesto':'Attivo') ?></span></td>
<td><?php if($unlocked&&(string)$u['id']!==(string)$user['id']): ?>
<form method="post" class="account-row"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($u['id']) ?>"><input type="hidden" name="action" value="role"><select name="role" aria-label="Ruolo"><?php foreach(SC_ROLES as $k=>$label): ?><option value="<?= e($k) ?>" <?= $k===$u['role']?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select><button class="ghost">Cambia</button></form>
<form method="post" class="account-row"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($u['id']) ?>"><button name="action" value="<?= $u['enabled']?'disable':'enable' ?>" class="ghost"><?= $u['enabled']?'Disabilita':'Riabilita' ?></button><?php if($u['enabled']): ?><button name="action" value="reset" class="danger" data-confirm="Il reset blocca subito credenziali e sessioni dell’utente. Continuare?">Reset password e MFA</button><?php endif; ?></form>
<?php else: ?>—<?php endif; ?></td></tr><?php endforeach; ?>
</tbody></table></div></section>
<aside class="panel"><h2>Invita utente</h2><p>L'utente imposterà autonomamente password e MFA.</p>
<?php if($unlocked): ?><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="invite"><label>Email<input name="email" type="email" maxlength="254" required></label>
<label>Ruolo<select name="role"><?php foreach(SC_ROLES as $k=>$label): ?><option value="<?= e($k) ?>" <?= $k==='viewer'?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><button>Genera invito</button></form><?php else: ?><p class="muted">Sblocca prima la gestione utenti.</p><?php endif; ?>
</aside></div>
<?php if($tokens): ?><section class="panel setup-next"><h2>Codici in attesa</h2><div class="table-wrap"><table><thead><tr><th>Destinatario</th><th>Tipo</th><th>Scadenza</th><th></th></tr></thead><tbody>
<?php foreach($tokens as $t): ?><tr><td><?= e($t['email']) ?></td><td><?= $t['purpose']==='invite'?'Invito':'Reset' ?></td><td><?= e(localDate($t['expires_at'])) ?></td><td><?php if($unlocked): ?><form method="post" class="inline"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($t['id']) ?>"><button name="action" value="cancel_token" class="ghost">Annulla codice</button></form><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><p class="muted">Annullare un codice di reset non riattiva le vecchie credenziali.</p></section><?php endif; ?>
<?php pageEnd(); ?>
