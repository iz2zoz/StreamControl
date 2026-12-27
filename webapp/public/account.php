<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireUser();
$error='';$message='';$recovery=[];
$pending=(int)($_SESSION['mfa_change']['until']??0)>=time()?$_SESSION['mfa_change']:null;
if(!$pending)unset($_SESSION['mfa_change']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');
    if($action==='cancel_mfa'){unset($_SESSION['mfa_change']);redirect('account.php');}
    elseif(!rate('account-change:'.$user['id'],12)){http_response_code(429);$error='Troppi tentativi. Attendi alcuni minuti.';}
    else{
        $db->beginTransaction();
        try{
            accountLock();$actor=lockActor($user);
            if($action==='finish_mfa'){
                if(!$pending||($counter=totpMatch($pending['secret'],field('new_otp'),time()))===null)
                    throw new DomainException('Sessione scaduta o codice del nuovo autenticatore non valido.');
                q('UPDATE sc_users SET totp_secret=?,last_totp=?,auth_version=auth_version+1 WHERE id=?',[seal($pending['secret'],$key),$counter,$user['id']]);
                $recovery=newRecoveryCodes($user['id']);$message='MFA aggiornata; vecchi codici invalidati.';
            }else{
                if(!in_array($action,['password','begin_mfa','recovery'],true))throw new DomainException('Operazione non valida.');
                if($action==='password'){
                    $pass=field('new_password');
                    if(!passwordPolicy($pass)||!hash_equals($pass,field('confirm')))throw new DomainException('Password da 14 a 72 byte e conferma identica.');
                }
                if(!verifyFactor($actor,field('current_password'),field('current_otp')))throw new DomainException('Password o secondo fattore non valido. Usa un nuovo codice TOTP.');
                if($action==='password'){
                    q('UPDATE sc_users SET password_hash=?,auth_version=auth_version+1 WHERE id=?',[makePassword($pass),$user['id']]);$message='Password aggiornata. Le altre sessioni sono state invalidate.';
                }elseif($action==='recovery'){
                    $recovery=newRecoveryCodes($user['id']); q('UPDATE sc_users SET auth_version=auth_version+1 WHERE id=?',[$user['id']]);$message='Codici di recupero rigenerati.';
                }else{
                    audit('user:'.$user['id'],'account.mfa_change_started');$db->commit();
                    session_regenerate_id(true);$_SESSION['csrf']=randomToken();$_SESSION['mfa_change']=['until'=>time()+600,'secret'=>b32encode(random_bytes(20))];
                    unset($_SESSION['admin_until']);redirect('account.php');
                }
            }
            cancelActorPairings($user['id']); revokeUserTokens($user['email']); audit('user:'.$user['id'],'account.'.$action);
            $db->commit();newSessionVersion($user);$user=requireUser();$pending=null;
        }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
        catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
    }
}
pageStart('Il mio account',true);
?>
<div class="heading"><div><h1>Il mio account</h1><p><?= e($user['email']) ?> · <?= e(SC_ROLES[$user['role']]) ?></p></div></div>
<?php notice($error);notice($message,'success'); ?>
<?php if($recovery): ?><section class="panel pairing-result"><h2>Nuovi codici di recupero</h2><p>Salvali in un luogo sicuro. I precedenti sono invalidi.</p><pre class="secret"><?= e(implode("\n",$recovery)) ?></pre></section><?php endif; ?>
<?php if($pending): ?><section class="panel account-panel"><h2>Associa il nuovo autenticatore</h2><p>Scansiona il QR. La vecchia MFA resta valida finché non confermi il nuovo codice.</p>
<div class="qr-panel"><canvas id="totp-qr" width="270" height="270" aria-label="QR TOTP"></canvas><p id="qr-message">Generazione QR locale.</p></div>
<pre class="secret" data-totp-secret><?= e($pending['secret']) ?></pre>
<form method="post" class="account-form"><?= csrfField() ?><input type="hidden" name="action" value="finish_mfa"><input type="hidden" name="email" value="<?= e($user['email']) ?>"><label>Codice del nuovo autenticatore<input name="new_otp" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" required autocomplete="one-time-code"></label><button>Conferma MFA</button></form>
<form method="post" class="setup-next"><?= csrfField() ?><button name="action" value="cancel_mfa" class="secondary">Annulla</button></form>
<script src="assets/totp-qr.js" defer></script></section>
<?php else: ?><div class="account-grid">
<section class="panel"><h2>Cambia password</h2><p>Conferma le credenziali attuali prima di scegliere la nuova password.</p><form method="post" class="account-form"><?= csrfField() ?><input type="hidden" name="action" value="password"><?php reauthFields(); ?><label>Nuova password<input name="new_password" type="password" maxlength="72" minlength="14" required autocomplete="new-password"></label><label>Conferma nuova password<input name="confirm" type="password" maxlength="72" minlength="14" required autocomplete="new-password"></label><button>Cambia password</button></form></section>
<section class="panel"><h2>Autenticazione a due fattori</h2><p>Sostituisci il dispositivo MFA, mantenendo valido il vecchio fino alla conferma.</p><form method="post" class="account-form"><?= csrfField() ?><input type="hidden" name="action" value="begin_mfa"><?php reauthFields(); ?><button>Configura nuovo autenticatore</button></form></section>
<section class="panel"><h2>Codici di recupero</h2><p>Genera 10 nuovi codici monouso invalidando quelli precedenti.</p><form method="post" class="account-form"><?= csrfField() ?><input type="hidden" name="action" value="recovery"><?php reauthFields(); ?><button>Rigenera codici</button></form></section>
</div><?php endif; ?><?php pageEnd(); ?>
