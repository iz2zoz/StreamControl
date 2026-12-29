<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/updates.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireAdmin();ensureObsSchema();ensureScheduleSchema();ensureUpdateSchema();
$error='';$notice=(string)($_SESSION['update_notice']??'');unset($_SESSION['update_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');
    try{
        $env=null;$before=updCatalog();
        if($action==='refresh'){
            if(!$before['public_key'])throw new DomainException('Configura prima la chiave pubblica.');
            if(!rate('update-refresh',5))throw new DomainException('Troppi controlli. Riprova più tardi.');
            $env=updFetch();
        }elseif($action==='import'){
            $raw=field('manifest');
            if(strlen($raw)>16384||!is_array($env=json_decode($raw,true,8)))throw new DomainException('Manifest JSON non valido.');
        }
        $db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!isAdmin($actor))throw new DomainException('Accesso amministratore richiesto.');
        $c=q('SELECT * FROM sc_update_catalog WHERE id=1 FOR UPDATE')->fetch();$now=time();updExpire($now);
        if($action==='settings'){
            $pem=trim(field('public_key'));$keyInfo=$pem!==''?updKey($pem):null;
            $fp=$keyInfo['fingerprint']??null;$changed=$fp!==$c['fingerprint'];
            q('UPDATE sc_update_catalog SET public_key=?,fingerprint=?,auto_refresh=? WHERE id=1',[$keyInfo['pem']??null,$fp,(int)($fp!==null&&field('auto_refresh')==='1')]);
            if($changed){
                q('UPDATE sc_update_catalog SET envelope=NULL,version=NULL,manifest_hash=NULL,checked_at=NULL,check_code=NULL WHERE id=1');
                q("UPDATE sc_update_jobs SET state='canceled',result_code='changed',finished_at=? WHERE state='queued'",[$now]);
            }
            audit('user:'.$actor['id'],'update.settings');$msg='Configurazione salvata.';
        }elseif($action==='refresh'||$action==='import'){
            if($c['fingerprint']!==$before['fingerprint'])throw new DomainException('La chiave è cambiata. Ripeti il controllo.');
            $v=updPublish($env,$c);audit('user:'.$actor['id'],'update.published',$v);$msg='Release verificata: '.$v;
        }elseif($action==='queue'){
            $m=updCurrent($c);if(!$m)throw new DomainException('Nessuna release verificata.');
            $target=field('agent');if($target!=='all'&&!updHex($target,32))throw new DomainException('Regia non valida.');
            $rows=q("SELECT a.id,u.* FROM sc_agents a JOIN sc_update_agents u ON u.agent_id=a.id WHERE a.revoked_at IS NULL".($target==='all'?'':' AND a.id=?')." ORDER BY a.id FOR UPDATE",$target==='all'?[]:[$target])->fetchAll();
            $n=0;foreach($rows as $a){
                if(!updEligible($a,$c,$now)||updPending($a['id']))continue;
                updQueue($a['id'],$m,$actor,$now);$n++;
            }
            $msg=$n.' richieste accodate. Ogni agent attenderà le condizioni di sicurezza.';
        }elseif($action==='cancel'){
            $id=field('job');if(!updHex($id,32))throw new DomainException('Richiesta non valida.');
            if(q("UPDATE sc_update_jobs SET state='canceled',finished_at=? WHERE id=? AND state='queued'",[$now,$id])->rowCount()!==1)throw new DomainException('Non più annullabile.');
            audit('user:'.$actor['id'],'update.canceled',$id);$msg='Richiesta annullata.';
        }else throw new DomainException('Operazione non valida.');
        $db->commit();$_SESSION['update_notice']=$msg;redirect('updates.php');
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        $error=$e instanceof DomainException?$e->getMessage():'Operazione non riuscita. Verifica il log PHP.';
    }
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
$c=updCatalog();$m=updCurrent($c);$now=time();
$agents=q('SELECT a.id,a.label,a.hostname,a.agent_version,u.version,u.mode,u.fingerprint,u.ready,u.reason,u.seen_at FROM sc_agents a LEFT JOIN sc_update_agents u ON u.agent_id=a.id WHERE a.revoked_at IS NULL ORDER BY a.label,a.id')->fetchAll();
$visibleCatalog=$m?$c:array_replace($c,['version'=>null]);
$rows=[];
foreach($agents as $a){
    $j=updPending($a['id']);$state=$j?updShownState($j,$now):null;
    $fresh=isset($a['seen_at'])&&(int)$a['seen_at']>=$now-150;
    $matching=!empty($c['fingerprint'])&&!empty($a['fingerprint'])&&$a['fingerprint']===$c['fingerprint'];
    $compatibility=updEligibility($a,$visibleCatalog,$now);
    $active=in_array($state,['queued','installing'],true);
    $central=$compatibility==='eligible'&&$state!=='installing'?updServerReadiness($a['id'],$now):null;
    $rows[]=['agent'=>$a,'job'=>$j,'state'=>$state,'fresh'=>$fresh,'matching'=>$matching,'compatibility'=>$compatibility,
        'central'=>$central,'queue'=>$compatibility==='eligible'&&!$active];
}
$history=q('SELECT j.*,a.label FROM sc_update_jobs j JOIN sc_agents a ON a.id=j.agent_id ORDER BY j.requested_at DESC,j.id DESC LIMIT 100')->fetchAll();
pageStart('Aggiornamenti',true);
?>
<div class="heading"><div><h1>Aggiornamenti agent</h1><p>Distribuzione controllata delle release Windows firmate.</p></div><div class="page-actions"><a class="button secondary" href="updates.php">Aggiorna stato</a></div></div>
<?php notice($error);notice($notice,'success'); ?>
<div class="metrics alert-metrics">
<div class="panel metric"><span class="badge <?= $m?'online':'waiting' ?>">Release verificata</span><strong><?= e($m['version']??'—') ?></strong></div>
<div class="panel metric"><span class="badge <?= $c['public_key']?'online':'waiting' ?>">Firma</span><span><?= $c['public_key']?'Chiave configurata':'Da configurare' ?></span></div>
<div class="panel metric"><span class="badge <?= $c['check_code']==='error'?'offline':'waiting' ?>">Ultimo controllo</span><span><?= $c['checked_at']?e(scheduleDate((int)$c['checked_at'])):'Mai eseguito' ?><?= $c['check_code']==='error'?' · non riuscito':'' ?></span></div>
</div>
<section class="panel"><div class="section-head setup-section-head"><div><h2>Postazioni</h2><p>Gli agent devono autorizzare localmente gli aggiornamenti. Non si può forzare l’installazione durante un evento o con OBS aperto.</p></div><form method="post" class="setup-actions"><?= csrfField() ?><input type="hidden" name="agent" value="all"><button name="action" value="queue" <?= !$m?'disabled':'' ?> data-confirm="Accodare l’aggiornamento a tutte le regie compatibili?">Aggiorna tutte le regie compatibili</button></form></div>
<div class="table-wrap update-table"><table><thead><tr><th>Regia</th><th>Versione e ultimo contatto</th><th>Modalità / firma</th><th>Prerequisiti</th><th>Richiesta</th></tr></thead><tbody>
<?php foreach($rows as $row): $a=$row['agent'];$j=$row['job'];$state=$row['state'];$fresh=$row['fresh'];$matching=$row['matching'];$compat=$row['compatibility'];$central=$row['central'];$localReady=$fresh&&(bool)$a['ready']; ?>
<tr><td><strong><?= e($a['label']) ?></strong><br><small><?= e($a['hostname']) ?></small></td>
<td><strong><?= e($a['version']??$a['agent_version']) ?></strong><br><small><?= $a['seen_at']?e(scheduleDate((int)$a['seen_at'],'d/m H:i:s')):'Mai' ?></small><br><span class="badge <?= in_array($compat,['current','ahead'],true)?'online':($compat==='stale'?'stale':'waiting') ?>"><?= e(UPDATE_ELIGIBILITY_LABELS[$compat]) ?></span></td>
<td><?= e(UPDATE_MODES[$a['mode']??'']??'Agent precedente') ?><br><small><?= !$c['fingerprint']?'Catalogo senza chiave':(!$a['fingerprint']?'Chiave assente':($matching?'Firma: corrispondente':'Firma: chiave diversa')) ?></small></td>
<td class="update-preflight">
<?php if($state==='installing'): ?><span class="badge waiting">Manutenzione autorizzata</span><small>L’agent deve reinstallarsi e confermare la nuova versione.</small>
<?php elseif($compat==='eligible'): ?>
<div><span class="badge <?= $localReady?'online':'waiting' ?>">Agent: <?= e(UPDATE_REASONS[$a['reason']]??'Non rilevato') ?></span></div>
<div><span class="badge <?= $central==='ready'?'online':'waiting' ?>">Server: <?= e(UPDATE_SERVER_REASONS[$central]??'Non verificato') ?></span></div>
<?php if($localReady&&$central==='ready'): ?><small>Pronto al momento del controllo; verrà verificato di nuovo prima dell’installazione.</small><?php endif; ?>
<?php elseif($compat==='current'): ?><small>Non occorre reinstallare.</small>
<?php else: ?><small><?= e(UPDATE_ELIGIBILITY_LABELS[$compat]) ?>.</small><?php endif; ?>
</td><td>
<?php if($j&&$state==='queued'): ?><span class="badge waiting">In attesa · <?= e($j['version']) ?></span><br><small>Scade <?= e(scheduleDate((int)$j['expires_at'],'d/m H:i')) ?></small><form method="post" class="setup-actions"><?= csrfField() ?><input type="hidden" name="job" value="<?= e($j['id']) ?>"><button class="secondary" name="action" value="cancel">Annulla</button></form>
<?php elseif($j&&$state==='installing'): ?><span class="badge waiting">In corso · <?= e($j['version']) ?></span><br><small>Autorizzato <?= e(scheduleDate((int)$j['claimed_at'],'d/m H:i')) ?></small>
<?php elseif($row['queue']): ?><form method="post"><?= csrfField() ?><input type="hidden" name="agent" value="<?= e($a['id']) ?>"><button class="secondary" name="action" value="queue">Accoda <?= e($m['version']) ?></button></form>
<?php else: ?>—<?php endif; ?></td></tr>
<?php endforeach; ?>
</tbody></table></div><?php if(!$agents): ?><p>Nessuna regia associata.</p><?php endif; ?>
<p class="hint">Il contatto indicato riguarda il servizio aggiornamenti. L’accodamento è consentito anche quando le condizioni non sono ancora soddisfatte; il download parte solo dopo il controllo locale e centrale. Le richieste scadono dopo 24 ore. Non programmare nuove dirette imminenti mentre una regia è in installazione.</p></section>
<section class="panel setup-next"><div class="section-head setup-section-head"><div><h2>Canale di distribuzione</h2><p><a href="https://github.com/iz2zoz/StreamControl/releases" target="_blank" rel="noopener noreferrer">GitHub · iz2zoz/StreamControl · Releases</a></p></div></div>
<form method="post" class="setup-form"><?= csrfField() ?><label>Chiave pubblica RSA di release (PEM)<textarea name="public_key" rows="6" maxlength="2048" placeholder="-----BEGIN PUBLIC KEY-----"><?= e($c['public_key']) ?></textarea></label>
<?php if($c['fingerprint']): ?><p class="hint update-fingerprint">Impronta SHA-256: <?= e($c['fingerprint']) ?></p><?php endif; ?>
<label class="check"><input type="checkbox" name="auto_refresh" value="1" <?= $c['auto_refresh']?'checked':'' ?>> Controlla automaticamente GitHub con il cron esistente</label>
<div class="setup-actions"><button name="action" value="settings" data-confirm="Salvare la chiave pubblica? Un cambio di chiave annulla le richieste in attesa.">Salva impostazioni</button></div></form>
<div class="setup-next"><form method="post" class="setup-actions"><?= csrfField() ?><button class="secondary" name="action" value="refresh" <?= !$c['public_key']?'disabled':'' ?>>Controlla GitHub ora</button></form></div>
<details class="setup-next"><summary>Importa manifest firmato (alternativa al controllo GitHub)</summary><form method="post" class="setup-form"><?= csrfField() ?><label>Contenuto di streamcontrol-update.json<textarea name="manifest" rows="5" maxlength="16384" required></textarea></label><div class="setup-actions"><button name="action" value="import">Verifica e importa</button></div></form></details>
<p class="hint">Inserire solo la chiave pubblica. La chiave privata rimane nel sistema che firma le release e non va caricata su Aruba o sugli agent. Le installazioni automatiche richiedono anche l’abilitazione locale.</p></section>
<section class="panel setup-next"><h2>Ultime richieste</h2><div class="table-wrap"><table><thead><tr><th>Regia</th><th>Versione</th><th>Richiesta</th><th>Autorizzazione</th><th>Esito</th></tr></thead><tbody>
<?php foreach($history as $j): $state=updShownState($j,$now);$code=$state!==$j['state']?'timeout':$j['result_code']; ?>
<tr><td><?= e($j['label']) ?></td><td><?= e($j['version']) ?></td><td><?= e(scheduleDate((int)$j['requested_at'])) ?></td><td><?= $j['claimed_at']?e(scheduleDate((int)$j['claimed_at'])):'—' ?></td>
<td><span class="badge <?= $state==='success'?'online':(in_array($state,['failed','unknown','rolled_back'],true)?'offline':'waiting') ?>"><?= e(UPDATE_STATES[$state]??'Sconosciuto') ?></span>
<?php if($code): ?><br><small><?= e(UPDATE_CODE_LABELS[$code]??'Esito non riconosciuto') ?></small><?php endif; ?>
<?php if($j['finished_at']&&$state===$j['state']): ?><br><small><?= e(scheduleDate((int)$j['finished_at'])) ?></small><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div><?php if(!$history): ?><p class="muted">Nessuna richiesta registrata.</p><?php endif; ?></section>
<?php pageEnd(); ?>
