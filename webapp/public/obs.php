<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit($_SERVER['REQUEST_METHOD']!=='GET'||($_GET['poll']??'')!=='1');
$user=requireUser();ensureObsSchema();
$id=$_GET['agent']??'';
if(!is_string($id)||!preg_match('/^[0-9a-f]{32}$/D',$id)){http_response_code(404);exit('Regia non trovata.');}
$url='obs.php?agent='.$id;
$agent=q('SELECT * FROM sc_agents WHERE id=?',[$id])->fetch();
if(!$agent){http_response_code(404);exit('Regia non trovata.');}
$error='';$message=(string)($_SESSION['obs_flash']??'');unset($_SESSION['obs_flash']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
    $action=field('action');
    $db->beginTransaction();
    try{
        accountLock();$actor=lockActor($user);
        if(!canManageRegies($actor))throw new DomainException('Operazione non autorizzata.');
        $locked=q('SELECT revoked_at FROM sc_agents WHERE id=? FOR UPDATE',[$id])->fetch();
        if(!$locked||$locked['revoked_at']!==null)throw new DomainException('Regia revocata.');
        if($action==='cancel_command'){
            $command=field('command_id');
            if(!preg_match('/^[0-9a-f]{32}$/D',$command))throw new DomainException('Comando non valido.');
            $n=q("UPDATE sc_obs_commands SET outcome='canceled',result_code='canceled',finished_at=UTC_TIMESTAMP()
                WHERE id=? AND agent_id=? AND dispatched_at IS NULL AND outcome IS NULL AND expires_at>UTC_TIMESTAMP()",[$command,$id])->rowCount();
            if(!$n)throw new DomainException('Comando già inviato, scaduto o annullato.');
            audit('user:'.$user['id'],'obs.canceled',$command);
            $message='Comando annullato prima della consegna.';
        }else{
            if(!isset(OBS_ACTIONS[$action]))throw new DomainException('Comando sconosciuto.');
            $snapshot=q('SELECT * FROM sc_obs_status WHERE agent_id=?',[$id])->fetch();
            if(!$snapshot||!obsFresh($snapshot)||!obsAllowed($snapshot,$action))
                throw new DomainException('Comando non disponibile: verifica lo stato OBS e il consenso locale.');
            if(obsPending($id))throw new DomainException('È già presente un comando in attesa di esito.');
            if(!rate('obs-command:'.$user['id'],30))throw new DomainException('Troppi comandi. Riprova più tardi.');
            $command=randomToken(16);
            q("INSERT INTO sc_obs_commands(id,agent_id,action,actor_id,actor_version,created_at,expires_at)
               VALUES(?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND))",[$command,$id,$action,$user['id'],$user['auth_version']]);
            audit('user:'.$user['id'],'obs.queued',$command);$message='Comando in coda. Attendi lo stato verificato dall’agent.';
        }
        $db->commit();$_SESSION['obs_flash']=$message;redirect($url);
    }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
    catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
}
$s=q('SELECT * FROM sc_obs_status WHERE agent_id=?',[$id])->fetch()?:null;
$fresh=$agent['revoked_at']===null && obsFresh($s);
$pending=obsPending($id);
$history=q('SELECT c.*,u.email FROM sc_obs_commands c JOIN sc_users u ON u.id=c.actor_id WHERE c.agent_id=? ORDER BY c.created_at DESC,c.id DESC LIMIT 50',[$id])->fetchAll();
pageStart('Controllo OBS',true);
?>
<div class="heading"><div><h1><?= e($agent['label']) ?></h1><p><?= e($agent['hostname']) ?> · Agent <?= e($agent['agent_version']) ?></p></div><a class="button secondary" href="index.php">Torna alle regie</a></div>
<?php notice($error);notice($message,'success'); ?>
<div class="layout" data-obs-refresh="<?= e($url) ?>">
<section class="panel"><div class="section-head"><h2>Stato OBS</h2><span class="badge <?= $fresh&&in_array($s['state'],['ready','streaming'],true)?'online':'stale' ?>"><?= $fresh?e(OBS_STATES[$s['state']]??'Sconosciuto'):'Stato non aggiornato' ?></span></div>
<dl class="obs-details"><dt>Streaming</dt><dd><?= !$fresh?'Non verificabile':match($s['state']){'streaming'=>'Attivo','reconnecting'=>'Riconnessione','ready','closed'=>'Non attivo',default=>'Non verificabile'} ?></dd>
<dt>Registrazione</dt><dd><?= $fresh&&in_array($s['state'],['ready','streaming','reconnecting','closed'],true)?($s['recording']?'Attiva':'Non attiva'):'Non verificabile' ?></dd>
<dt>Controllo remoto</dt><dd><?= $fresh?($s['remote_enabled']?'Abilitato in locale':'Disabilitato in locale'):'Non verificabile' ?></dd>
<dt>Ultimo rilevamento</dt><dd><?= e(localDate($s['updated_at']??null)) ?></dd></dl>
<p class="hint">Lo stato riguarda l’encoder OBS, non conferma la pubblicazione su YouTube.</p></section>
<aside class="panel"><h2>Comandi OBS</h2>
<?php if(!$fresh): ?><p>Stato non recente. Nessun comando può essere accodato.</p>
<?php elseif(!$s['remote_enabled']): ?><p>Abilita il controllo remoto nel pannello OBS dell'agent.</p>
<?php elseif(!canManageRegies($user)): ?><p>Accesso in consultazione.</p>
<?php elseif($pending): ?><p>Comando <strong><?= e(OBS_ACTIONS[$pending['action']]) ?></strong> · <?= e(obsCommandLabel($pending)) ?>.</p>
<?php if($pending['dispatched_at']===null): ?><form method="post"><?= csrfField() ?><input type="hidden" name="command_id" value="<?= e($pending['id']) ?>"><button class="ghost" name="action" value="cancel_command">Annulla comando</button></form><?php endif; ?>
<?php else: ?><div class="obs-actions">
<?php foreach(OBS_ACTIONS as $code=>$label): ?><form method="post"><?= csrfField() ?><button name="action" value="<?= e($code) ?>" <?= obsAllowed($s,$code)?'':'disabled' ?> <?= in_array($code,['close','start_stream','stop_stream'],true)?'data-confirm="'.e($label.' sulla regia '.$agent['label'].'?').'"':'' ?>><?= e($label) ?></button></form><?php endforeach; ?>
</div><p class="hint">Scadenza 60 s prima dell’invio. Nessun reinvio automatico. La chiusura richiede che gli output siano fermi.</p><?php endif; ?>
</aside></div>
<section class="panel setup-next"><h2>Storico comandi</h2>
<?php if(!$history): ?><p class="muted">Nessun comando registrato.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Richiesto</th><th>Comando</th><th>Operatore</th><th>Esito</th></tr></thead><tbody>
<?php foreach($history as $c): ?><tr><td><?= e(localDate($c['created_at'])) ?></td><td><?= e(OBS_ACTIONS[$c['action']]) ?></td><td><?= e($c['email']) ?></td><td><strong><?= e(obsCommandLabel($c)) ?></strong><?php if($c['result_code']): ?><small><?= e(OBS_RESULTS[$c['result_code']]??'') ?></small><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php pageEnd(); ?>
