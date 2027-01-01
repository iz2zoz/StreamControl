<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireUser();ensureYoutubeSchema();
$id=$_GET['event']??'';if(!scheduleId($id)){http_response_code(404);exit('Evento non valido.');}
$event=q('SELECT e.*,a.label AS agent_label FROM sc_schedule_events e JOIN sc_agents a ON a.id=e.agent_id AND a.revoked_at IS NULL WHERE e.id=?',[$id])->fetch();
if(!$event){http_response_code(404);exit('Evento non trovato.');}
$agent=$event['agent_id'];$error='';$notice=(string)($_SESSION['override_notice']??'');unset($_SESSION['override_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
    $locked=false;
    try{
        $action=field('action');$token=field('token');$minutes=$action==='extend'?scheduleInt(field('minutes'),0,720,'Durata'):0;
        if(!scheduleId($token)||!overrideActionValid($action,$minutes))throw new DomainException('Azione non valida.');
        ytLock();$locked=true;$db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!canManageRegies($actor))throw new DomainException('Operazione non autorizzata.');
        if(!q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL FOR UPDATE',[$agent])->fetchColumn())throw new DomainException('Regia revocata.');
        $fresh=q('SELECT * FROM sc_schedule_events WHERE id=? AND agent_id=? FOR UPDATE',[$id,$agent])->fetch();
        if(!$fresh||(string)$fresh['revision']!==field('revision'))throw new DomainException('Evento modificato. Ricarica.');
        overrideQueue($fresh,$actor,$token,$action,$minutes,time());
        $db->commit();ytUnlock();$locked=false;$_SESSION['override_notice']='Richiesta in coda: attendi conferma della regia. Non è ancora un comando eseguito.';
        redirect('override.php?event='.$id);
    }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();}
    catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
    finally{if($locked)ytUnlock();}
}
$s=overrideState($agent);$active=overrideDecode($s['current_json']??null);
$now=time();$fresh=$s&&strtotime($s['synced_at'].' UTC')>=$now-20;
$own=$active&&$active['event_id']===$id&&$active['revision']===(int)$event['revision'];
$cmd=q('SELECT * FROM sc_override_commands WHERE event_id=? ORDER BY created_at DESC,id DESC LIMIT 10',[$id])->fetchAll();
$queued=q("SELECT id FROM sc_override_commands WHERE agent_id=? AND status='queued' AND expires_at>?",[$agent,$now])->fetchColumn();
$phases=array_column(q('SELECT * FROM sc_schedule_results WHERE event_id=? AND revision=?',[$id,$event['revision']])->fetchAll(),null,'phase');
$phaseStart=$phases['start']['outcome']??null;$phaseStop=$phases['stop']['outcome']??null;
$job=ytJob($id);
$availability=canManageRegies($user)?overrideContext($event,$now):array_fill_keys(array_keys(OVERRIDE_ACTIONS),'Accesso in consultazione.');
$can=static fn(string $action)=>$availability[$action]==='';
$early=(int)$event['prepare_at']>$now+7200;
$effectiveStop=$own&&in_array($active['mode'],['start','rearm','extend','stop'],true)?$active['until']:(int)$event['stop_at'];
$conflicts=q('SELECT id,title,prepare_at,close_at FROM sc_schedule_events WHERE agent_id=? AND id<>? AND canceled=0 AND close_at>=? AND prepare_at<=? ORDER BY prepare_at LIMIT 12',[$agent,$id,$now,$now+86400])->fetchAll();
pageStart('Override palinsesto',true);
?>
<div class="heading"><div><h1>Override palinsesto</h1><p><?= e($event['agent_label']) ?> · <?= e($event['title']) ?></p></div><div class="schedule-actions"><a class="button secondary" href="palinsesto.php?regia=<?= e($agent) ?>&amp;from=<?= e(scheduleDate((int)$event['start_at'],'Y-m-d')) ?>#event-<?= e($id) ?>">Palinsesto</a><a class="button secondary" href="override.php?event=<?= e($id) ?>">Aggiorna</a></div></div>
<?php notice($error);notice($notice,'success'); ?>
<section class="panel">
<div class="section-head"><h2>Stato della regia</h2><span class="badge <?= $own?'stale':($fresh?'online':'offline') ?>"><?= $own?'OVERRIDE ATTIVO':($fresh?'Sincronizzata':'Stato non recente') ?></span></div>
<p>Evento: <?= e(scheduleDate((int)$event['start_at']).' – '.scheduleDate((int)$event['end_at'])) ?> · <?= e($event['profile_name'].' / '.$event['collection_name']) ?></p>
<p class="muted">Ultimo sync override: <?= $s?e(localDate($s['synced_at'])):'Mai' ?> · <?= !empty($s['remote_enabled'])?'Consenso remoto presente':'Consenso remoto assente' ?></p>
<?php if($active): ?><p class="notice"><?= e(OVERRIDE_MODES[$active['mode']]) ?> · <?= $own?'Questo evento':'Altro evento' ?> · <?= e(scheduleDate($active['at'])) ?><?php if(!$own): ?> · <a href="override.php?event=<?= e($active['event_id']) ?>">Apri evento riservato</a><?php endif; ?></p><?php endif; ?>
<?php if($own&&$active['mode']==='extend'): ?><p>Stop effettivo: <strong><?= $active['until']?e(scheduleDate($active['until'])):'A tempo indeterminato' ?></strong></p><?php elseif($own&&in_array($active['mode'],['start','rearm','stop'],true)): ?><p>Stop effettivo: <strong><?= e(scheduleDate($effectiveStop)) ?></strong></p><?php endif; ?>
<?php if($job): ?><p>Broadcast YouTube: <?= e(YT_LABELS[$job['status']]??$job['status']) ?><?= $job['broadcast_id']?' · stesso link e stessa chiave':'' ?>. Auto start/stop dipendono da YouTube.</p><?php endif; ?>
<?php if($own&&$active['mode']==='fault'): ?><p class="notice">Esito incerto o fase fallita. Verifica OBS in locale. Se l’avvio non è stato eseguito, puoi richiedere un recupero esplicito; altrimenti usa il controllo manuale. Nessun reinvio automatico.</p><?php endif; ?>
</section>
<section class="panel setup-next"><h2>Intervento sull’evento</h2>
<p class="hint">L'intervento riserva la regia a questo evento. Gli altri eventi non vengono riprogrammati; se si sovrappongono potranno essere saltati. Lo start richiede automazione abilitata, cache valida e profilo corretto. Lo stop agisce solo sullo stream posseduto dallo scheduler.</p>
<?php if(!in_array('',array_values($availability),true)): ?><p class="notice"><?= e($availability['start_now']) ?><?= $availability['stop_now']!==$availability['start_now']?' · Stop: '.e($availability['stop_now']):'' ?></p><?php elseif($early&&$can('start_now')): ?><p class="notice">Avvio anticipato: il palinsesto è già sulla macchina. Questa occorrenza si svolgerà ora per la durata encoder prevista e non ripartirà alla data originale. Il link YouTube non viene modificato.</p><?php endif; ?>
<?php if(schedulePast($event,$now)&&!$own&&canManageRegies($user)): ?><p><a class="button secondary" href="palinsesto.php?regia=<?= e($agent) ?>&amp;copy=<?= e($id) ?>">Riprogramma evento</a></p><?php endif; ?>
<?php if(!$can('start_now')&&$can('hold')): ?><p class="hint">Avvio: <?= e($availability['start_now']) ?></p><?php endif; ?>
<form method="post" class="override-control"><?= csrfField() ?><input type="hidden" name="token" value="<?= e($s['token']??'') ?>"><input type="hidden" name="revision" value="<?= e($event['revision']) ?>">
<div class="override-grid">
<button name="action" value="hold" class="secondary" <?= $can('hold')?'':'disabled' ?> title="<?= e($availability['hold']) ?>" data-confirm="Sospendere l’avvio di questo evento?">Sospendi avvio</button>
<button name="action" value="start_now" <?= $can('start_now')?'':'disabled' ?> data-confirm="<?= e($early?'Avviare subito, per la durata encoder prevista? L’evento non ripartirà alla data originale.':'Preparare OBS e avviare subito questo evento?') ?>" title="<?= e($availability['start_now']) ?>">Avvia ora</button>
<button name="action" value="stop_now" class="danger" <?= $can('stop_now')?'':'disabled' ?> title="<?= e($availability['stop_now']) ?>" data-confirm="Terminare subito lo stream di questo evento?">Termina ora</button>
<button name="action" value="resume" class="secondary" <?= $can('resume')?'':'disabled' ?> title="<?= e($availability['resume']) ?>" data-confirm="Ripristinare l’automazione? Se l’orario di stop è superato la live verrà terminata.">Ripristina auto</button>
</div>
<div class="schedule-actions"><button name="action" value="retry_now" <?= $can('retry_now')?'':'disabled' ?> title="<?= e($availability['retry_now']) ?>" data-confirm="Ripetere preparazione e avvio sullo stesso evento? OBS deve essere chiuso o inattivo. Il termine previsto non cambia.">Recupera e avvia</button></div>
<p class="hint">Il recupero crea un nuovo tentativo, mantiene lo stesso evento e il link YouTube. Non ritenta uno start già riuscito o incerto. Disponibile nella finestra prevista, prima degli ultimi tre minuti.</p>
<div class="override-extend"><label>Prolungamento<select name="minutes"><option value="15">15 minuti</option><option value="30">30 minuti</option><option value="60">60 minuti</option><option value="120">120 minuti</option><option value="0">Tempo indeterminato</option></select></label><button name="action" value="extend" <?= $can('extend')?'':'disabled' ?> title="<?= e($availability['extend']) ?>" data-confirm="Prolungare la diretta? Verifica le sovrapposizioni e la chiave YouTube.">Prolunga diretta</button></div>
</form>
<p class="hint">Lo stop e la chiusura OBS mantengono le protezioni di proprietà. Il prolungamento ritarda anche la chiusura e non cambia l'evento su YouTube Studio.</p></section>
<?php if($conflicts): ?><section class="panel setup-next"><h2>Altri eventi della regia nelle prossime 24 ore</h2><div class="schedule-list"><?php foreach($conflicts as $other): ?><p><a href="override.php?event=<?= e($other['id']) ?>"><?= e($other['title']) ?></a> · <?= e(scheduleDate((int)$other['prepare_at']).' – '.scheduleDate((int)$other['close_at'])) ?><?php if($own&&($effectiveStop===0||(int)$other['prepare_at']<$effectiveStop+((int)$event['close_at']-(int)$event['stop_at'])+60)): ?> <span class="badge stale">Possibile conflitto</span><?php endif; ?></p><?php endforeach; ?></div></section><?php endif; ?>
<section class="panel setup-next"><h2>Richieste recenti</h2><?php if(!$cmd): ?><p class="muted">Nessuna richiesta web.</p><?php else: ?><div class="schedule-list"><?php foreach($cmd as $c): $state=$c['status']==='queued'&&(int)$c['expires_at']<=$now?'expired':$c['status']; ?><div class="schedule-event"><div class="section-head"><strong><?= e(OVERRIDE_ACTIONS[$c['action']]??$c['action']) ?></strong><span class="badge <?= $state==='accepted'?'online':'stale' ?>"><?= e(['queued'=>'In attesa','accepted'=>'Acquisita','rejected'=>'Rifiutata','expired'=>'Scaduta / da verificare'][$state]??$state) ?></span></div><small><?= e(localDate($c['created_at'])) ?><?= $c['code']?' · '.e(OVERRIDE_CODES[$c['code']]??$c['code']):'' ?></small></div><?php endforeach; ?></div><?php endif; ?><p class="hint">Acquisita significa registrata dall’agent: verifica le fasi OBS nel palinsesto, non è ancora una conferma di avvio o stop.</p></section>
<?php
$history=q('SELECT revision,phase,outcome,code,observed_at FROM sc_schedule_results WHERE event_id=? AND revision<? ORDER BY revision DESC,observed_at DESC LIMIT 40',[$id,$event['revision']])->fetchAll();
if($history): ?><section class="panel setup-next"><h2>Esiti dei tentativi precedenti</h2><div class="schedule-list"><?php foreach($history as $r): ?><p>Rev. <?= e((string)$r['revision']) ?> · <?= e(SCHEDULE_PHASES[$r['phase']]??$r['phase']) ?> · <?= e(SCHEDULE_RESULTS[$r['outcome']]??$r['outcome']) ?> · <?= e(SCHEDULE_CODES[$r['code']]??$r['code']) ?> · <?= e(scheduleDate((int)$r['observed_at'])) ?></p><?php endforeach; ?></div></section><?php endif; ?>
<?php pageEnd(); ?>
