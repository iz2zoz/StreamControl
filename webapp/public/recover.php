<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();
if(currentUser())redirect('account.php');
$error='';$issued=null;
if((int)($_SESSION['owner_challenge_until']??0)<time()){
    $_SESSION['owner_challenge']=randomToken();$_SESSION['owner_challenge_until']=time()+900;
}
$challenge=(string)$_SESSION['owner_challenge'];$filename='sc-recover-'.$challenge.'.key';
$proof=dirname(__DIR__).'/private/'.$filename;
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');
    if($action==='download'){
        header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="'.$filename.'"');
        echo $challenge."\n";exit;
    }elseif($action==='recover'){
        $email=canonicalEmail(field('email'));
        if(!rate('owner-recover:'.ip(),12)){http_response_code(429);$error='Troppi tentativi. Riprova più tardi.';}
        else{
            clearstatcache(true,$proof);
            $valid=preg_match('/^[a-f0-9]{64}$/D',$challenge)&& (int)$_SESSION['owner_challenge_until']>=time() &&
                is_file($proof)&&!is_link($proof)&&filesize($proof)<=128&&hash_equals($challenge,trim((string)file_get_contents($proof)));
            if(!$valid||!validEmail($email))$error='File di autorizzazione mancante, scaduto o dati non validi.';
            elseif(!@unlink($proof))$error='Impossibile consumare il file. Verifica i permessi di private.';
            else{
                unset($_SESSION['owner_challenge'],$_SESSION['owner_challenge_until']);
                $db->beginTransaction();
                try{
                    accountLock();
                    $target=q("SELECT id,email,role FROM sc_users WHERE email=? AND role='admin' AND enabled=1 FOR UPDATE",[$email])->fetch();
                    if(!$target)throw new DomainException('Recupero non eseguibile. Verifica l’email dell’amministratore e ripeti con un nuovo file.');
                    $issued=issueUserToken('reset',$target['email'],$target['role'],(string)$target['id'],null);
                    audit('owner:hosting','user.owner_reset',(string)$target['id']);$db->commit();
                    $_SESSION=[];session_regenerate_id(true);$_SESSION['csrf']=randomToken();
                }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
                catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
            }
        }
    }else{http_response_code(400);$error='Operazione non valida.';}
}
pageStart('Recupero amministratore');
?>
<div class="panel auth-panel"><h1>Recupero amministratore</h1><?php notice($error); ?>
<?php if($issued): ?><p>Le vecchie credenziali sono bloccate. Conserva temporaneamente questo codice, valido un'ora e monouso:</p><pre class="secret"><?= e($issued) ?></pre><a href="enroll.php" class="button">Imposta nuova password e MFA</a>
<?php else: ?><p>Usare solo se non hai più accesso all'amministratore. Verifica che la directory private sia protetta e carica il file di autorizzazione monouso via FTPS/SFTP; serve il controllo dell'hosting. La procedura non è un reset pubblico via email.</p>
<form method="post"><?= csrfField() ?><button name="action" value="download" class="secondary">Scarica file (15 minuti)</button></form>
<form method="post" class="setup-next"><?= csrfField() ?><div class="muted">Dopo il caricamento nella cartella private, inserisci l'email dell'amministratore.</div><label>Email amministratore<input name="email" type="email" maxlength="254" required></label><button name="action" value="recover">Verifica e genera reset</button></form>
<?php endif; ?></div><?php pageEnd(); ?>
