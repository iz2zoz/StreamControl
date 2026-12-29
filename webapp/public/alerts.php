<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/view.php';
require dirname(__DIR__).'/private/alerts.php';
requireAccountsSchema();sessionInit();$user=requireUser();ensureAlertsSchema();
$error='';$notice=(string)($_SESSION['alert_notice']??'');unset($_SESSION['alert_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();if(!isAdmin($user)){http_response_code(403);exit('Accesso amministratore richiesto.');}
    try{
        $action=field('action');
        if(in_array($action,['ack','purge'],true)){
            ensureYoutubeSchema();alLock();
            try{
                $db->beginTransaction();accountLock();$actor=lockActor($user);
                if(!isAdmin($actor))throw new DomainException('Accesso amministratore richiesto.');
                if($action==='ack'){
                    alAcknowledge(field('incident'),time());audit('user:'.$actor['id'],'alerts.ack',field('incident'));
                    $_SESSION['alert_notice']='Anomalia storica presa in carico. Non verrà riaperta dal prossimo controllo finché la stessa condizione persiste.';
                }else{
                    $n=alPurgeClosed();audit('user:'.$actor['id'],'alerts.purge',(string)$n);
                    $_SESSION['alert_notice']=$n.' allarmi chiusi eliminati. Gli allarmi attivi e le notifiche ancora in coda sono conservati.';
                }
                $db->commit();
            }finally{if($db->inTransaction())$db->rollBack();alUnlock();}
            redirect('alerts.php?stato=closed');
        }
        if($action!=='scan')throw new DomainException('Operazione non valida.');
        $db->beginTransaction();accountLock();$actor=lockActor($user);if(!isAdmin($actor))throw new DomainException('Accesso amministratore richiesto.');
        if(!rate('alerts-manual',6))throw new DomainException('Troppi controlli manuali. Attendi qualche minuto.');
        audit('user:'.$actor['id'],'alerts.manual_scan');$db->commit();
        $r=alRun(false);$_SESSION['alert_notice']='Controllo completato: '.$r['opened'].' nuovi allarmi, '.$r['closed'].' chiusi, '.$r['sent'].' notifiche accettate.';
        redirect('alerts.php');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof DomainException?$e->getMessage():'Controllo non riuscito. Riferimento diagnostico: '.alDiagnostic($e).'. Comunica questo codice per l’assistenza.';}
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
$summary=alSummary(time());
$agents=q('SELECT id,label FROM sc_agents ORDER BY label,id')->fetchAll();$byId=array_column($agents,null,'id');
$selected=$_GET['regia']??'all';if(!is_string($selected)||($selected!=='all'&&$selected!=='system'&&!isset($byId[$selected])))$selected='all';
$state=$_GET['stato']??'open';if(!in_array($state,['open','closed','all'],true))$state='open';
$conditions=[];$params=[];
if($selected==='system')$conditions[]='agent_id IS NULL';elseif($selected!=='all'){$conditions[]='agent_id=?';$params[]=$selected;}
if($state==='open')$conditions[]='active_key IS NOT NULL AND k.incident_id IS NULL';elseif($state==='closed')$conditions[]='(active_key IS NULL OR k.incident_id IS NOT NULL)';
$rows=q('SELECT i.*,k.acknowledged_at FROM sc_alert_incidents i LEFT JOIN sc_alert_ack k ON k.incident_id=i.id'.($conditions?' WHERE '.implode(' AND ',$conditions):'').' ORDER BY (active_key IS NULL OR k.incident_id IS NOT NULL),opened_at DESC,i.id DESC LIMIT 200',$params)->fetchAll();
$deliveries=[];
if($rows){$ids=array_column($rows,'id');foreach(q('SELECT incident_id,transition,channel,status,attempts,updated_at FROM sc_alert_outbox WHERE incident_id IN ('.implode(',',array_fill(0,count($ids),'?')).') ORDER BY id',$ids)->fetchAll() as $n)$deliveries[$n['incident_id']][]=$n;}
$statuses=['queued'=>'In coda','sending'=>'In invio','sent'=>'Accettata dal servizio','failed'=>'Errore invio','uncertain'=>'Esito incerto','skipped'=>'Non inviata'];
$resolutions=['recovered'=>'Rientrato','ended'=>'Monitoraggio terminato','disabled'=>'Regola disattivata'];
pageStart('Allarmi',true);
?>
<div class="heading"><div><h1>Centro allarmi</h1><p>Supervisione delle regie, dello scheduler e del cron.</p></div><div class="page-actions"><a class="button secondary" href="alerts.php">Aggiorna</a><?php if(isAdmin($user)): ?><a class="button secondary" href="alerts_setup.php">Configura notifiche</a><?php endif; ?></div></div>
<?php notice($error);notice($notice,'success'); ?>
<div class="metrics alert-metrics">
<div class="panel metric"><span class="badge <?= $summary['critical']?'offline':'online' ?>">Critici attivi</span><strong><?= e($summary['critical']) ?></strong></div>
<div class="panel metric"><span class="badge <?= $summary['open']-$summary['critical']?'stale':'online' ?>">Avvisi attivi</span><strong><?= e($summary['open']-$summary['critical']) ?></strong></div>
<div class="panel metric"><span class="badge <?= $summary['late']?'offline':($summary['last_cron']?'online':'waiting') ?>">Cron <?= $summary['late']?'in ritardo':($summary['last_cron']?'attivo':'in attesa') ?></span><span><?= $summary['last_cron']?e(scheduleDate((int)$summary['last_cron'])):'Nessun passaggio automatico' ?></span></div>
<div class="panel metric"><span class="badge waiting">Ultimo controllo</span><span><?= $summary['last_scan']?e(scheduleDate((int)$summary['last_scan'])):'Mai eseguito' ?></span></div>
</div>
<?php if($summary['late']): ?><p class="notice error">Il cron non ha effettuato un controllo entro l'intervallo previsto. Il cron fermo non può notificare il proprio guasto: usa il watchdog indipendente oppure un controllo manuale. Verifica il pannello hosting e l’intervallo atteso in Configura notifiche. Il controllo manuale e il watchdog non aggiornano l’ora del cron principale.</p><?php endif; ?>
<section class="panel"><div class="section-head setup-section-head"><div><h2>Incidenti</h2><p>Le segnalazioni si basano sui campioni OBS e sugli esiti registrati, non sulla verifica della riproduzione dal sito YouTube.</p></div>
<?php if(isAdmin($user)): ?><form method="post" class="setup-actions"><?= csrfField() ?><button name="action" value="scan" data-confirm="Eseguire ora un controllo e inviare le notifiche abilitate?">Controlla ora</button><button class="danger" name="action" value="purge" data-confirm="Eliminare fino a 1000 incidenti chiusi, esclusi quelli con notifiche in corso?">Pulisci allarmi chiusi</button></form><?php endif; ?></div>
<form method="get" class="schedule-actions alerts-select"><label>Regia<select name="regia"><option value="all" <?= $selected==='all'?'selected':'' ?>>Tutte</option><option value="system" <?= $selected==='system'?'selected':'' ?>>Sistema</option><?php foreach($agents as $a): ?><option value="<?= e($a['id']) ?>" <?= $selected===$a['id']?'selected':'' ?>><?= e($a['label']) ?></option><?php endforeach; ?></select></label>
<label>Stato<select name="stato"><?php foreach(['open'=>'Attivi','closed'=>'Chiusi','all'=>'Tutti'] as $k=>$label): ?><option value="<?= e($k) ?>" <?= $state===$k?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><button class="secondary">Filtra</button></form>
<?php if(!$rows): ?><p class="muted setup-next"><?= $summary['last_scan']?'Nessun incidente corrispondente.':'Attendi il primo passaggio cron oppure avvia il controllo manuale.' ?></p><?php endif; ?>
<div class="alert-delivery-summary"><span class="badge <?= $summary['pending']?'stale':'revoked' ?>"><?= e($summary['pending']) ?> consegne in attesa</span><span class="badge <?= $summary['delivery_errors']?'offline':'revoked' ?>"><?= e($summary['delivery_errors']) ?> invii falliti/incerti nelle ultime 24 ore</span></div>
<div class="alerts-list"><?php foreach($rows as $i): $info=ALERT_KINDS[$i['kind']]??['Allarme','warning'];$ack=$i['acknowledged_at']!==null;$open=$i['active_key']!==null&&!$ack; ?>
<article class="setup-mini-card alert-item"><div class="section-head"><div><h3><?= e($info[0]) ?></h3><p><?= $i['agent_label']!==''?e($i['agent_label']):'Sistema' ?><?= $i['event_label']!==''?' · '.e($i['event_label']):'' ?></p></div><span class="badge <?= $open?($info[1]==='critical'?'offline':'stale'):'revoked' ?>"><?= $open?($info[1]==='critical'?'Critico':'Attenzione'):e($ack?'Risolto manualmente':($resolutions[$i['resolution']]??'Chiuso')) ?></span></div>
<p><?= e($i['detail']) ?></p><small>Aperto <?= e(scheduleDate((int)$i['opened_at'])) ?> · Ultimo riscontro <?= e(scheduleDate((int)$i['seen_at'])) ?><?= $ack?' · Presa in carico '.e(scheduleDate((int)$i['acknowledged_at'])):(!$open?' · Chiuso '.e(scheduleDate((int)$i['resolved_at'])):'') ?></small>
<div class="alert-links"><?php if($i['agent_id']!==null&&isset($byId[$i['agent_id']])): ?><a href="obs.php?agent=<?= e($i['agent_id']) ?>">Regia</a><?php if($i['event_id']): ?><a href="palinsesto.php?regia=<?= e($i['agent_id']) ?>">Palinsesto</a><?php endif; ?><?php endif; ?></div>
<?php if(isAdmin($user)&&$open&&alCanAcknowledge($i,time())): ?><form method="post" class="setup-actions"><?= csrfField() ?><input type="hidden" name="incident" value="<?= e($i['id']) ?>"><button class="secondary" name="action" value="ack" data-confirm="Hai verificato che l’anomalia di questo evento concluso è risolta?">Risolto manualmente</button></form><?php endif; ?>
<?php if(isset($deliveries[$i['id']])): ?><div class="alert-deliveries"><?php foreach($deliveries[$i['id']] as $n): ?><small><?= $n['channel']==='telegram'?'Telegram':'E-mail' ?> · <?= $n['transition']==='opened'?'Apertura':'Ripristino' ?>: <strong><?= e($statuses[$n['status']]??'Sconosciuta') ?></strong> (<?= e($n['attempts']) ?> tentativi)</small><?php endforeach; ?></div><?php else: ?><small>Nessuna notifica in coda.</small><?php endif; ?></article>
<?php endforeach; ?></div>
<p class="hint">Il controllo è periodico e non comanda OBS. Le anomalie brevi tra due campioni possono non essere rilevate. Un incidente senza dati recenti non è considerato risolto. Storico: 90 giorni; visualizzati al massimo 200 risultati. Le anomalie di eventi conclusi possono essere prese in carico manualmente; guasti della regia, cron e streaming in corso rimangono monitorati. La pulizia non elimina incidenti ancora monitorati.</p></section>
<?php pageEnd(); ?>
