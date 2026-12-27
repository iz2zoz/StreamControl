<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();
if(currentUser())redirect('account.php');
$error='';$recovery=[];
function activeToken(string $hash,bool $lock=false): array|false {
    return q('SELECT * FROM sc_user_tokens WHERE token_hash=? AND used_at IS NULL AND canceled_at IS NULL AND expires_at>UTC_TIMESTAMP()'.($lock?' FOR UPDATE':''),[$hash])->fetch();
}
$pending=(int)($_SESSION['enroll']['until']??0)>=time()?$_SESSION['enroll']:null;
$entry=$pending?activeToken($pending['hash']):false;
if(!$entry){unset($_SESSION['enroll']);$pending=null;}
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');
    if($action==='unlock'){
        $code=trim(field('code'));
        if(!rate('enroll-ip:'.ip(),15)) {http_response_code(429);$error='Troppi tentativi. Riprova più tardi.';}
        elseif(!preg_match('/^[0-9a-f]{64}$/D',$code)||!($found=activeToken(tokenHash($code))))$error='Codice non valido o scaduto.';
        else{
            $_SESSION=[];session_regenerate_id(true);$_SESSION['csrf']=randomToken();
            $_SESSION['enroll']=['hash'=>tokenHash($code),'secret'=>b32encode(random_bytes(20)),'until'=>time()+900];
            redirect('enroll.php');
        }
    } elseif($action==='complete'&&$pending&&$entry){
        $pass=field('password');
        if(!rate('enroll-complete:'.$entry['id'],12)){http_response_code(429);$error='Troppi tentativi.';}
        elseif(!passwordPolicy($pass)||!hash_equals($pass,field('confirm')))$error='Password da 14 a 72 byte, conferma identica.';
        elseif(($counter=totpMatch($pending['secret'],field('otp'),time()))===null)$error='Codice TOTP non valido.';
        else{
            $db->beginTransaction();
            try{
                accountLock();$locked=activeToken($pending['hash'],true);
                if(!$locked)throw new DomainException('Codice scaduto o già utilizzato.');
                if($locked['purpose']==='invite'){
                    if(!roleValid($locked['role'])||q('SELECT id FROM sc_users WHERE email=?',[$locked['email']])->fetchColumn()!==false)throw new DomainException('Invito non più valido.');
                    q('INSERT INTO sc_users(email,password_hash,totp_secret,last_totp,role,created_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())',
                        [$locked['email'],makePassword($pass),seal($pending['secret'],$key),$counter,$locked['role']]);
                    $uid=$db->lastInsertId();
                } elseif($locked['purpose']==='reset'){
                    $target=q('SELECT * FROM sc_users WHERE id=? AND email=? FOR UPDATE',[$locked['user_id'],$locked['email']])->fetch();
                    if(!$target||!$target['enabled']||!$target['reset_required'])throw new DomainException('Reset non più valido.');
                    $uid=$target['id'];
                    q('UPDATE sc_users SET password_hash=?,totp_secret=?,last_totp=?,reset_required=0,auth_version=auth_version+1 WHERE id=?',
                        [makePassword($pass),seal($pending['secret'],$key),$counter,$uid]);
                }else throw new DomainException('Codice non valido.');
                $recovery=newRecoveryCodes($uid);
                q('UPDATE sc_user_tokens SET used_at=UTC_TIMESTAMP() WHERE id=?',[$locked['id']]);revokeUserTokens($locked['email']);
                audit('user:'.$uid,'user.'.$locked['purpose'].'_completed',(string)$locked['id']);
                $db->commit();$_SESSION=[];session_regenerate_id(true);$_SESSION['csrf']=randomToken();$pending=null;
            }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
            catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
        }
    }else{$error='Sessione di attivazione scaduta. Inserisci nuovamente il codice.';}
}
pageStart('Attiva account');
?>
<div class="panel auth-panel"><h1><?= $recovery?'Account pronto':'Attiva o recupera account' ?></h1><?php notice($error); ?>
<?php if($recovery): ?><h2>Codici di recupero</h2><p>Conservali in un luogo sicuro: vengono mostrati una sola volta.</p><pre class="secret"><?= e(implode("\n",$recovery)) ?></pre><p>Accedi con il prossimo codice TOTP.</p><a class="button" href="index.php">Accedi</a>
<?php elseif(!$pending): ?><p>Inserisci il codice ricevuto dall'amministratore. Un codice non viene spedito automaticamente via email.</p><form method="post"><?= csrfField() ?><input type="hidden" name="action" value="unlock"><label>Codice monouso<input name="code" required maxlength="64" autocomplete="off"></label><button>Continua</button></form>
<?php else: ?><p>Imposta una nuova password e scansiona il QR nell'app di autenticazione.</p>
<div class="qr-panel"><canvas id="totp-qr" width="270" height="270" aria-label="QR TOTP"></canvas><p id="qr-message">Generazione QR locale.</p></div><pre class="secret" data-totp-secret><?= e($pending['secret']) ?></pre>
<form method="post"><?= csrfField() ?><input type="hidden" name="action" value="complete"><label>Email<input name="email" value="<?= e($entry['email']) ?>" readonly></label><label>Nuova password<input name="password" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label><label>Conferma<input name="confirm" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label><label>Codice TOTP<input name="otp" required inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></label><button>Attiva account</button></form><script src="assets/totp-qr.js" defer></script>
<?php endif; ?></div><?php pageEnd(); ?>
