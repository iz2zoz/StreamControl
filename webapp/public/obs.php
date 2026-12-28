<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/view.php';
require dirname(__DIR__).'/private/multiview.php';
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
            if(!isset(OBS_ACTIONS[$action])||obsSwitchAction($action))throw new DomainException('Comando sconosciuto.');
            $snapshot=q('SELECT * FROM sc_obs_status WHERE agent_id=?',[$id])->fetch();
            $detailRow=q('SELECT * FROM sc_obs_details WHERE agent_id=?',[$id])->fetch()?:null;
            $details=obsDecodeDetails($detailRow);
            $target=obsSelection($action)?field('target'):null;
            if(!$snapshot||!obsFresh($snapshot)||!obsAllowed($snapshot,$action,$details,$target))
                throw new DomainException('Comando non disponibile: verifica lo stato OBS e il consenso locale.');
            if(obsPending($id))throw new DomainException('È già presente un comando in attesa di esito.');
            if(!rate('obs-command:'.$user['id'],30))throw new DomainException('Troppi comandi. Riprova più tardi.');
            $command=randomToken(16);
            q("INSERT INTO sc_obs_commands(id,agent_id,action,actor_id,actor_version,created_at,expires_at)
               VALUES(?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL 60 SECOND))",[$command,$id,$action,$user['id'],$user['auth_version']]);
            if($target!==null)q('INSERT INTO sc_obs_command_targets(command_id,target_name) VALUES(?,?)',[$command,$target]);
            audit('user:'.$user['id'],'obs.queued',$command);$message='Comando in coda. Attendi lo stato verificato dall’agent.';
        }
        $db->commit();$_SESSION['obs_flash']=$message;redirect($url);
    }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
    catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
}
$s=q('SELECT * FROM sc_obs_status WHERE agent_id=?',[$id])->fetch()?:null;
$fresh=$agent['revoked_at']===null && obsFresh($s);
$pending=obsPending($id);
$detailRow=q('SELECT * FROM sc_obs_details WHERE agent_id=?',[$id])->fetch()?:null;
$details=$fresh?obsDecodeDetails($detailRow):null;
$catalog=catalogForAgent($id);
$health=obsHealth($fresh?$s['state']:'unknown',$details);
$history=q('SELECT c.*,u.email,t.target_name FROM sc_obs_commands c JOIN sc_users u ON u.id=c.actor_id LEFT JOIN sc_obs_command_targets t ON t.command_id=c.id WHERE c.agent_id=? ORDER BY c.created_at DESC,c.id DESC LIMIT 50',[$id])->fetchAll();
pageStart('Controllo OBS',true);
?>
<div class="heading"><div><h1><?= e($agent['label']) ?></h1><p><?= e($agent['hostname']) ?> · Agent <?= e($agent['agent_version']) ?></p></div><div class="page-actions"><a class="button" href="switcher.php?agent=<?= e($id) ?>">Regia live</a><a class="button secondary" href="index.php">Torna alle regie</a></div></div>
<?php notice($error);notice($message,'success'); ?>
<div class="layout" data-obs-refresh="<?= e($url) ?>">
<section class="panel"><div class="section-head"><h2>Stato OBS</h2><span class="badge <?= $fresh&&in_array($s['state'],['ready','streaming'],true)?'online':'stale' ?>"><?= $fresh?e(OBS_STATES[$s['state']]??'Sconosciuto'):'Stato non aggiornato' ?></span></div>
<dl class="obs-details"><dt>Streaming</dt><dd><?= !$fresh?'Non verificabile':match($s['state']){'streaming'=>'Attivo','reconnecting'=>'Riconnessione','ready','closed'=>'Non attivo',default=>'Non verificabile'} ?></dd>
<dt>Registrazione</dt><dd><?= $fresh&&in_array($s['state'],['ready','streaming','reconnecting','closed'],true)?($s['recording']?'Attiva':'Non attiva'):'Non verificabile' ?></dd>
<dt>Controllo remoto</dt><dd><?= $fresh?($s['remote_enabled']?'Abilitato in locale':'Disabilitato in locale'):'Non verificabile' ?></dd>
<dt>Cambio configurazione remoto</dt><dd><?= $details===null?'Non verificabile':($details['selection_enabled']?'Abilitato in locale':'Disabilitato in locale') ?></dd>
<dt>Profilo attivo</dt><dd><?= e($details['profile']??'—') ?></dd>
<dt>Raccolta scene</dt><dd><?= e($details['collection']??'—') ?></dd>
<dt>Ultimo rilevamento</dt><dd><?= e(localDate($s['updated_at']??null)) ?></dd></dl>
<p class="hint">Lo stato riguarda l’encoder OBS, non conferma la pubblicazione su YouTube.</p></section>
<aside class="panel"><h2>Comandi OBS</h2>
<?php if(!$fresh): ?><p>Stato non recente. Nessun comando può essere accodato.</p>
<?php elseif(!$s['remote_enabled']): ?><p>Abilita il controllo remoto nel pannello OBS dell'agent.</p>
<?php elseif(!canManageRegies($user)): ?><p>Accesso in consultazione.</p>
<?php elseif($pending): ?><p>Comando <strong><?= e(OBS_ACTIONS[$pending['action']]) ?></strong> · <?= e(obsCommandLabel($pending)) ?>.</p>
<?php if($pending['dispatched_at']===null): ?><form method="post"><?= csrfField() ?><input type="hidden" name="command_id" value="<?= e($pending['id']) ?>"><button class="ghost" name="action" value="cancel_command">Annulla comando</button></form><?php endif; ?>
<?php else: ?><div class="obs-actions">
<?php foreach(OBS_ACTIONS as $code=>$label): if(obsSelection($code)||obsSwitchAction($code))continue; ?><form method="post"><?= csrfField() ?><button name="action" value="<?= e($code) ?>" <?= obsAllowed($s,$code,$details)?'':'disabled' ?> <?= in_array($code,['close','start_stream','stop_stream','start_record','stop_record'],true)?'data-confirm="'.e($label.' sulla regia '.$agent['label'].'?').'"':'' ?>><?= e($label) ?></button></form><?php endforeach; ?>
</div>
<h3 class="setup-next">Configurazione OBS</h3>
<?php if($details===null): ?><p class="hint">Catalogo non disponibile: apri OBS per aggiornare il catalogo live.</p>
<?php elseif(empty($details['selection_enabled'])): ?><p class="hint">Abilita il consenso al cambio profilo/raccolta nell'agent.</p>
<?php else: ?>
<?php foreach(['set_profile'=>['profiles','profile','Profilo'],'set_collection'=>['collections','collection','Raccolta scene']] as $code=>[$list,$current,$label]):
$names=$details[$list]??[];$allowed=count($names)>0&&obsAllowed($s,$code,$details,$names[0]); ?>
<form method="post" class="obs-select-form"><?= csrfField() ?><label><?= e($label) ?><select name="target" <?= $allowed?'':'disabled' ?> required>
<?php if(!$names): ?><option value="">Nessun elemento disponibile</option><?php endif; ?>
<?php foreach($names as $name): ?><option value="<?= e($name) ?>" <?= $name===($details[$current]??null)?'selected':'' ?>><?= e($name) ?></option><?php endforeach; ?>
</select></label><button name="action" value="<?= e($code) ?>" <?= $allowed?'':'disabled' ?> data-confirm="<?= e('Applicare il nuovo '.$label.' alla regia '.$agent['label'].'?') ?>">Applica</button></form>
<?php endforeach; ?><p class="hint">Il cambio è consentito soltanto con tutti gli output fermi. Non avvia lo streaming.</p>
<?php endif; ?>
<p class="hint">Scadenza 60 s prima dell’invio. Nessun reinvio automatico. La chiusura richiede che gli output siano fermi.</p><?php endif; ?>
</aside></div>
<section class="panel setup-next"><h2>Catalogo memorizzato</h2>
<p class="hint">Ultimo elenco rilevato da OBS. Rimane disponibile anche a OBS chiuso o agent offline; non indica il profilo attivo e non autorizza comandi.</p>
<div class="catalog-grid">
<?php foreach(['profiles'=>'Profili','collections'=>'Raccolte scene'] as $kind=>$label): $entry=$catalog[$kind]??null; ?>
<div><h3><?= e($label) ?></h3>
<?php if($entry): ?><p class="muted">Rilevato <?= e(localDate($entry['observed_at'])) ?></p><ul><?php foreach($entry['names'] as $name): ?><li><?= e($name) ?></li><?php endforeach; ?></ul>
<?php else: ?><p class="muted">Non ancora rilevato</p><?php endif; ?></div><?php endforeach; ?>
</div></section>
<section class="panel setup-next">
<div class="section-head"><h2>Telemetria istantanea</h2><?php if($details): ?><span class="muted"><?= e(localDate($detailRow['updated_at'])) ?></span><?php endif; ?></div>
<?php if($details===null): ?><p class="muted">Dati non disponibili o non aggiornati. Nessun valore precedente viene presentato come attuale.</p><?php else: ?>
<div class="obs-telemetry-grid">
<div class="obs-telemetry"><span>Bitrate streaming OBS</span><strong><?= e(obsRate($details,'stream_kbps')) ?></strong><span class="badge <?= e($health[1]) ?>"><?= e($health[0]) ?></span></div>
<div class="obs-telemetry"><span>Upload scheda di rete</span><strong><?= e(obsRate($details,'up_kbps')) ?></strong><small><?= e($details['nic']??'Scheda non individuata') ?></small></div>
<div class="obs-telemetry"><span>Download scheda di rete</span><strong><?= e(obsRate($details,'down_kbps')) ?></strong><small><?= e($details['nic']??'Scheda non individuata') ?></small></div>
<div class="obs-telemetry"><span>Durata streaming</span><strong><?= e(obsDuration($details)) ?></strong><small>Congestione <?= e(obsMetric($details,'congestion_pct','%')) ?></small></div>
<div class="obs-telemetry"><span>FPS effettivi</span><strong><?= e(obsMetric($details,'fps','fps')) ?></strong><small>Render medio <?= e(obsMetric($details,'render_ms','ms',2)) ?></small></div>
<div class="obs-telemetry"><span>Carico CPU riportato da OBS</span><strong><?= e(obsMetric($details,'cpu_pct','%')) ?></strong><small>RAM OBS <?= e(obsMetric($details,'memory_mb','MB')) ?></small></div>
<div class="obs-telemetry"><span>Frame saltati dal flusso</span><strong><?= e(obsMetric($details,'stream_skipped','',0)) ?></strong><small>Nel campione <?= e(obsMetric($details,'stream_skipped_delta','',0)) ?> · Frame totali <?= e(obsMetric($details,'stream_frames','',0)) ?></small></div>
<div class="obs-telemetry"><span>Frame saltati da OBS</span><strong><?= e(obsMetric($details,'render_skipped','',0)) ?></strong><small>Render · output thread <?= e(obsMetric($details,'encode_skipped','',0)) ?></small></div>
</div><p class="hint">La banda di rete è il traffico misurato sulla scheda selezionata, non la capacità della connessione e non un test Internet. Il flusso regolare è una stima locale; non conferma la ricezione su YouTube.</p>
<?php endif; ?></section>
<section class="panel setup-next"><h2>Storico comandi</h2>
<?php if(!$history): ?><p class="muted">Nessun comando registrato.</p><?php else: ?>
<div class="table-wrap"><table><thead><tr><th>Richiesto</th><th>Comando</th><th>Operatore</th><th>Esito</th></tr></thead><tbody>
<?php foreach($history as $c): ?><tr><td><?= e(localDate($c['created_at'])) ?></td><td><?= e(OBS_ACTIONS[$c['action']]??$c['action']) ?><?php if($c['target_name']!==null): ?><small><?= e($c['target_name']) ?></small><?php endif; ?></td><td><?= e($c['email']) ?></td><td><strong><?= e(obsCommandLabel($c)) ?></strong><?php if($c['result_code']): ?><small><?= e(OBS_RESULTS[$c['result_code']]??'') ?></small><?php endif; ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
</section>
<?php pageEnd(); ?>
