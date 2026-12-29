<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/reports.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireUser();
if(!in_array($_SERVER['REQUEST_METHOD'],['GET','POST'],true)){http_response_code(405);exit;}
ensureObsSchema();ensureYoutubeSchema();ensureReportSchema();
$error='';$notice=(string)($_SESSION['report_notice']??'');unset($_SESSION['report_notice']);
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();if(!isAdmin($user)){http_response_code(403);exit('Accesso riservato agli amministratori.');}
    try{
        $action=field('action');
        if($action==='retention'){
            $days=field('days');if(!ctype_digit($days)||!in_array((int)$days,REPORT_RETENTION,true))throw new DomainException('Conservazione non valida.');
            $db->beginTransaction();accountLock();$actor=lockActor($user);
            if(!isAdmin($actor))throw new DomainException('Accesso riservato agli amministratori.');
            q('UPDATE sc_report_settings SET retention_days=? WHERE id=1',[(int)$days]);
            audit('user:'.$actor['id'],'report.retention',$days);$db->commit();
            $_SESSION['report_notice']='Conservazione salvata. La pulizia avverrà con il cron.';
        }elseif($action==='cleanup'){
            // Revalidate permissions before deleting data. Maintenance uses saved policy,
            // never a user-provided cutoff; ordinary reports are read-only.
            $db->beginTransaction();accountLock();$actor=lockActor($user);
            if(!isAdmin($actor))throw new DomainException('Accesso riservato agli amministratori.');
            audit('user:'.$actor['id'],'report.cleanup');$db->commit();
            $r=reportMaintenance();$_SESSION['report_notice']='Pulizia: '.$r['closed'].' sessioni senza contatto chiuse come incerte, '.$r['deleted'].' aggregati scaduti eliminati.';
        }else throw new DomainException('Azione non valida.');
        redirect('reports.php');
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof DomainException?$e->getMessage():'Operazione non riuscita. Verifica il log PHP.';if(!($e instanceof DomainException))reportFailure($e);}
}
$now=time();$zone=new DateTimeZone($cfg['timezone']);$settings=reportSettings();
$get=static fn(string $k,string $default):string=>is_string($_GET[$k]??null)?$_GET[$k]:$default;
$view=$get('view','events');if(!in_array($view,['events','sessions','actions'],true))$view='events';
try{[$from,$to,$begin,$end]=reportRange($_GET['from']??null,$_GET['to']??null,$zone,$now);}
catch(DomainException $ex){$error=$ex->getMessage();[$from,$to,$begin,$end]=reportRange(null,null,$zone,$now);}
$agents=q('SELECT id,label,revoked_at FROM sc_agents ORDER BY label,id')->fetchAll();
$channels=q('SELECT id,title FROM sc_yt_channels ORDER BY title,id')->fetchAll();
$agent=$get('regia','all');if(!in_array($agent,array_merge(['all'],array_column($agents,'id')),true)){$error='Regia non valida.';$agent='all';}
$channel=$get('channel','all');if($view==='actions')$channel='all';elseif(!in_array($channel,array_merge(['all','none'],array_column($channels,'id')),true)){$error='Canale non valido.';$channel='all';}
$states=$view==='events'?REPORT_EVENT_STATES:($view==='sessions'?REPORT_ENDS:[]);
$status=$get('status','all');if(!isset($states[$status]))$status='all';
[$sql,$params,$order]=reportQuery($view,$begin,$end,$agent,$channel,$status,$now);
$base=['view'=>$view,'from'=>$from,'to'=>$to,'regia'=>$agent,'channel'=>$channel,'status'=>$status];
$link=static fn(array $extra=[]):string=>'reports.php?'.http_build_query(array_replace($base,$extra),'','&',PHP_QUERY_RFC3986);
$aggregate='COUNT(*) AS total';
if($view==='sessions')$aggregate.=",COALESCE(SUM(observed_seconds),0) AS seconds,COALESCE(SUM(reconnects),0) AS reconnects,
 COALESCE(SUM(bitrate_sum),0) AS bitrate_sum,COALESCE(SUM(bitrate_n),0) AS bitrate_n,
 COALESCE(SUM(CASE WHEN report_state IN ('lost_contact','restart') THEN 1 ELSE 0 END),0) AS uncertain, COALESCE(SUM(CASE WHEN report_state='early_stop' THEN 1 ELSE 0 END),0) AS early";
elseif($view==='events')$aggregate.=",COALESCE(SUM(CASE WHEN report_state='completed' THEN 1 ELSE 0 END),0) AS completed,
 COALESCE(SUM(CASE WHEN report_state IN ('missing','uncertain','not_started') THEN 1 ELSE 0 END),0) AS uncertain,
 COALESCE(SUM(CASE WHEN remote_override=1 OR observed_override=1 OR start_code='manual' OR stop_code='manual' THEN 1 ELSE 0 END),0) AS manual";
$stats=q("SELECT $aggregate FROM ($sql) report_rows",$params)->fetch();$total=(int)$stats['total'];
$at=static fn($v):string=>$v===null?'—':scheduleDate((int)$v,'d/m/Y H:i:s');
$numeric=static fn($v,int $digits=1):string=>$v===null?'—':number_format((float)$v,$digits,',','');
$csvNum=static fn($v,int $digits=1):string=>$v===null?'':number_format((float)$v,$digits,',','');
$csvAt=static fn($v):string=>$v===null?'':scheduleDate((int)$v,'Y-m-d H:i:s P');
$manual=static fn(array $r):bool=>!empty($r['remote_override'])||!empty($r['observed_override'])||($r['start_code']??null)==='manual'||($r['stop_code']??null)==='manual';
$verifiedDuration=static fn(array $r):?int=>$r['start_outcome']==='ok'&&$r['stop_outcome']==='ok'&&$r['start_code']==='verified'&&$r['stop_code']==='verified'&&(int)$r['actual_stop']>=(int)$r['actual_start']?(int)$r['actual_stop']-(int)$r['actual_start']:null;
$phase=static fn($result,$code):string=>$result===null?'—':(SCHEDULE_RESULTS[$result]??'Da verificare').' · '.(SCHEDULE_CODES[$code]??'');
if($get('export','')==='csv'&&$_SERVER['REQUEST_METHOD']==='GET'){
    if($error!==''){http_response_code(422);exit(e($error));}
    if($total>10000){http_response_code(422);exit('Esportazione limitata a 10.000 righe. Riduci l’intervallo.');}
    $rows=q("$sql ORDER BY $order LIMIT 10001",$params)->fetchAll();
    if(count($rows)>10000){http_response_code(422);exit('Esportazione limitata a 10.000 righe. Riduci l’intervallo.');}
    header('Content-Type: text/csv; charset=utf-8');header('Content-Disposition: attachment; filename="streamcontrol-'.$view.'.csv"');
    $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
    $write=static function(array $v)use($out):void{fputcsv($out,array_map('reportCsvText',$v),';','"','',"\r\n");};
    if($view==='events'){
        $write(['Titolo','Regia','Canale','Inizio previsto','Fine prevista','Start encoder previsto','Stop encoder previsto','Verifica start','Verifica stop','Secondi tra verifiche','Esito start','Esito stop','Esito scheduler','Override rilevato','Video']);
        foreach($rows as $r)$write([$r['title'],$r['regia'],$r['channel'],$csvAt($r['start_at']),$csvAt($r['end_at']),$csvAt($r['stream_at']),$csvAt($r['stop_at']),$r['start_outcome']==='ok'?$csvAt($r['actual_start']):'',$r['stop_outcome']==='ok'?$csvAt($r['actual_stop']):'',$verifiedDuration($r),$phase($r['start_outcome'],$r['start_code']),$phase($r['stop_outcome'],$r['stop_code']),REPORT_EVENT_STATES[$r['report_state']],$manual($r)?'Sì':'No',reportVideoUrl($r['broadcast_id'])]);
    }elseif($view==='sessions'){
        $write(['Regia','Evento associato per riscontro temporale','Canale','Video','Avvio stimato OBS','Prima osservazione','Ultima osservazione','Fine osservata','Secondi osservati','Esito osservazione','Campioni','Campioni bitrate','Bitrate medio kbps','Bitrate min kbps','Bitrate max kbps','Campioni congestione','Congestione media %','Congestione max %','Frame persi osservati','Frame totali osservati','Intervalli contatori validi','Riconnessioni osservate']);
        foreach($rows as $r)$write([$r['regia'],$r['title'],$r['channel'],reportVideoUrl($r['broadcast_id']),$csvAt($r['origin_at']),$csvAt($r['first_seen']),$csvAt($r['last_seen']),$r['end_reason']==='observed_stop'?$csvAt($r['ended_at']):'',$r['observed_seconds'],REPORT_ENDS[$r['report_state']],$r['samples'],$r['bitrate_n'],$csvNum(reportMean($r,'bitrate')),$csvNum($r['bitrate_min']),$csvNum($r['bitrate_max']),$r['congestion_n'],$csvNum(reportMean($r,'congestion')),$csvNum($r['congestion_max']),(int)$r['counter_n']>0?$r['skipped_delta']:'',(int)$r['counter_n']>0?$r['frames_delta']:'',$r['counter_n'],$r['reconnects']]);
    }else{
        $write(['Data richiesta o rilevazione','Regia','Origine','Intervento','Destinazione','Evento','Esito']);
        foreach($rows as $r)$write([$csvAt($r['when_at']),$r['regia'],$r['kind'],reportActionLabel($r),$r['target'],$r['event_title'],reportActionOutcome($r)]);
    }
    fclose($out);exit;
}
$page=max(1,min(max(1,(int)ceil($total/100)),(int)$get('page','1')));$offset=($page-1)*100;
$rows=q("$sql ORDER BY $order LIMIT 100 OFFSET $offset",$params)->fetchAll();
$groups=[];
if($view!=='actions'&&$total>0){
    $groupMetrics=$view==='sessions'?'SUM(observed_seconds) AS seconds,SUM(bitrate_sum) AS bitrate_sum,SUM(bitrate_n) AS bitrate_n,SUM(reconnects) AS reconnects':"SUM(CASE WHEN report_state='completed' THEN 1 ELSE 0 END) AS completed,SUM(CASE WHEN report_state IN ('missing','uncertain','not_started') THEN 1 ELSE 0 END) AS uncertain";
    $groups=q("SELECT agent_id,regia,channel_id,channel,COUNT(*) AS total,$groupMetrics FROM ($sql) report_group GROUP BY agent_id,regia,channel_id,channel ORDER BY regia,channel,agent_id,channel_id LIMIT 101",$params)->fetchAll();
}
pageStart('Storico e statistiche',true);
?>
<div class="heading"><div><h1>Storico e statistiche</h1><p>Esiti dello scheduler, sessioni encoder e interventi sulle regie.</p></div><div class="page-actions"><a class="button secondary" href="<?= e($link(['export'=>'csv'])) ?>">Esporta CSV</a><?php if(isAdmin($user)): ?><a class="button secondary" href="#conservazione">Conservazione</a><?php endif; ?></div></div>
<?php notice($error);notice($notice,'success'); ?>
<div class="report-tabs" role="navigation" aria-label="Tipo di storico">
<?php foreach(['events'=>'Palinsesto ed esiti','sessions'=>'Sessioni OBS','actions'=>'Interventi'] as $k=>$label): ?><a class="button <?= $view===$k?'':'secondary' ?>" <?= $view===$k?'aria-current="page"':'' ?> href="<?= e($link(['view'=>$k,'status'=>'all'])) ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>
<section class="panel setup-next report-filter">
<form method="get" class="report-filters">
<input type="hidden" name="view" value="<?= e($view) ?>">
<label>Dal<input name="from" type="date" value="<?= e($from) ?>" required></label><label>Al<input name="to" type="date" value="<?= e($to) ?>" required></label>
<label>Regia<select name="regia"><option value="all">Tutte</option><?php foreach($agents as $r): ?><option value="<?= e($r['id']) ?>" <?= $agent===$r['id']?'selected':'' ?>><?= e($r['label'].($r['revoked_at']?' (revocata)':'')) ?></option><?php endforeach; ?></select></label>
<?php if($view!=='actions'): ?><label>Canale YouTube<select name="channel"><option value="all">Tutti</option><option value="none" <?= $channel==='none'?'selected':'' ?>>Non associato</option><?php foreach($channels as $r): ?><option value="<?= e($r['id']) ?>" <?= $channel===$r['id']?'selected':'' ?>><?= e($r['title']) ?></option><?php endforeach; ?></select></label><label>Esito<select name="status"><option value="all">Tutti</option><?php foreach($states as $k=>$label): ?><option value="<?= e($k) ?>" <?= $status===$k?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><?php endif; ?>
<button type="submit">Applica</button></form>
</section>
<div class="metrics alert-metrics setup-next">
<div class="panel metric"><span class="muted"><?= $view==='events'?'Eventi':($view==='sessions'?'Sessioni osservate':'Interventi registrati') ?></span><strong><?= e($total) ?></strong></div>
<?php if($view==='events'): ?><div class="panel metric"><span class="muted">Start e stop verificati</span><strong><?= e((int)$stats['completed']) ?></strong></div><div class="panel metric"><span class="muted">Errori / esiti mancanti o incerti</span><strong><?= e((int)$stats['uncertain']) ?></strong></div><div class="panel metric"><span class="muted">Evento con override</span><strong><?= e((int)$stats['manual']) ?></strong></div>
<?php elseif($view==='sessions'): ?><div class="panel metric"><span class="muted">Tempo osservato (h:m:s)</span><strong><?= e(reportDuration((int)$stats['seconds'])) ?></strong></div><div class="panel metric"><span class="muted">Bitrate medio campioni validi</span><strong><?= (int)$stats['bitrate_n']>0?e($numeric((float)$stats['bitrate_sum']/(int)$stats['bitrate_n'],0)).' kb/s':'—' ?></strong></div><div class="panel metric"><span class="muted">Riconnessioni osservate</span><strong><?= e((int)$stats['reconnects']) ?></strong><small><?= e((int)$stats['uncertain']) ?> segmenti con fine incerta o possibile nuovo avvio · <?= e((int)$stats['early']) ?> fini anticipate rispetto allo stop previsto</small></div><?php endif; ?>
</div>
<section class="panel setup-next">
<div class="section-head"><h2><?= e(['events'=>'Eventi programmati','sessions'=>'Sessioni OBS iniziate nel periodo','actions'=>'Interventi richiesti o rilevati'][$view]) ?></h2><span class="muted"><?= e($total) ?> risultati</span></div>
<?php if($view==='events'): ?><p class="hint">Esiti registrati dall’agent, non una conferma della visione su YouTube. Gli orari di verifica sono quelli delle fasi encoder; “già fermo” non identifica l’istante reale di stop.</p>
<?php elseif($view==='sessions'): ?><p class="hint">Non più di un campione ogni 30 secondi, aggregati senza payload OBS. Dopo oltre 90 s senza osservazioni attive la fine resta incerta; una nuova sessione può essere un segmento della stessa diretta. Il tempo osservato è l’intervallo tra prima e ultima osservazione, non la durata pubblicata. L’associazione al palinsesto si basa su un unico start verificato compatibile con l’avvio stimato OBS.</p>
<?php else: ?><p class="hint">Comandi inviati dalla webapp e cambi override rilevati dall’agent. Commutazioni effettuate direttamente in OBS o da Companion non sono tracciate. L’ora è quella di richiesta o rilevazione, non necessariamente quella di esecuzione.</p><?php endif; ?>
<div class="table-wrap"><table class="report-table"><thead><tr>
<?php if($view==='events'): ?><th>Evento / regia</th><th>Previsto</th><th>Start</th><th>Stop</th><th>Esito</th>
<?php elseif($view==='sessions'): ?><th>Regia / evento</th><th>Osservazione</th><th>Bitrate (kb/s)</th><th>Congestione</th><th>Frame persi</th><th>Esito</th>
<?php else: ?><th>Data</th><th>Regia</th><th>Intervento</th><th>Esito</th><?php endif; ?></tr></thead><tbody>
<?php foreach($rows as $r): ?>
<?php if($view==='events'): ?>
<tr><td><strong><?= e($r['title']) ?></strong><small><?= e($r['regia']) ?><?= $r['channel']?' · '.e($r['channel']):'' ?></small><?php if($url=reportVideoUrl($r['broadcast_id'])): ?><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer">Video YouTube</a><?php endif; ?></td><td><?= e($at($r['start_at'])) ?><small>Fine <?= e($at($r['end_at'])) ?></small><small>Encoder <?= e(scheduleDate((int)$r['stream_at'],'H:i')) ?>–<?= e(scheduleDate((int)$r['stop_at'],'H:i')) ?></small></td>
<td><?= e($r['start_outcome']==='ok'?$at($r['actual_start']):'—') ?><small><?= e($phase($r['start_outcome'],$r['start_code'])) ?></small></td>
<td><?= e($r['stop_outcome']==='ok'?$at($r['actual_stop']):'—') ?><small><?= e($phase($r['stop_outcome'],$r['stop_code'])) ?></small></td>
<td><span class="badge <?= $r['report_state']==='completed'?'online':(in_array($r['report_state'],['not_started','uncertain','missing'],true)?'offline':'waiting') ?>"><?= e(REPORT_EVENT_STATES[$r['report_state']]) ?></span><?php if(($duration=$verifiedDuration($r))!==null): ?><small>Tra verifiche: <?= e(reportDuration($duration)) ?></small><?php endif; ?><?php if($manual($r)): ?><small>Override rilevato</small><?php endif; ?></td></tr>
<?php elseif($view==='sessions'): ?>
<tr><td><strong><?= e($r['regia']) ?></strong><small><?= e($r['title']??'Non associata al palinsesto') ?></small><?php if($r['channel']): ?><small><?= e($r['channel']) ?></small><?php endif; ?><?php if($url=reportVideoUrl($r['broadcast_id'])): ?><a href="<?= e($url) ?>" target="_blank" rel="noopener noreferrer">Video YouTube</a><?php endif; ?></td>
<td><?= e($at($r['first_seen'])) ?><small>Ultima <?= e($at($r['last_seen'])) ?></small><?php if($r['origin_at']!==null): ?><small>Avvio stimato <?= e($at($r['origin_at'])) ?></small><?php endif; ?><small><?= e(reportDuration((int)$r['observed_seconds'])) ?> osservati</small></td>
<td><strong><?= e($numeric(reportMean($r,'bitrate'),0)) ?></strong><small>Min / max <?= e($numeric($r['bitrate_min'],0)) ?> / <?= e($numeric($r['bitrate_max'],0)) ?></small><small><?= e($r['bitrate_n']) ?>/<?= e($r['samples']) ?> campioni validi</small></td>
<td><?= e($numeric(reportMean($r,'congestion'))) ?><?= (int)$r['congestion_n']>0?' %':'' ?><small>Max <?= e($numeric($r['congestion_max'])) ?><?= (int)$r['congestion_n']>0?' %':'' ?></small><small><?= e($r['congestion_n']) ?>/<?= e($r['samples']) ?> campioni validi</small></td>
<td><?= (int)$r['counter_n']>0?e($r['skipped_delta']).' / '.e($r['frames_delta']):'—' ?><small><?= e($r['counter_n']) ?> intervalli contatori</small></td>
<td><span class="badge <?= in_array($r['report_state'],['active','observed_stop'],true)?'online':'waiting' ?>"><?= e(REPORT_ENDS[$r['report_state']]) ?></span><?php if($r['end_reason']==='observed_stop'): ?><small><?= e($at($r['ended_at'])) ?></small><?php endif; ?><small><?= e($r['reconnects']) ?> riconnessioni osservate</small></td></tr>
<?php else: ?>
<tr><td><?= e($at($r['when_at'])) ?></td><td><?= e($r['regia']) ?></td><td><?= e(reportActionLabel($r)) ?><small><?= e($r['target']??$r['event_title']??'') ?></small><small><?= $r['kind']==='agent'?'Agent (stato rilevato)':'Dashboard' ?></small></td><td><?= e(reportActionOutcome($r)) ?><small><?= e($r['kind']==='obs'?(OBS_RESULTS[$r['code']??'']??''):(OVERRIDE_CODES[$r['code']??'']??'')) ?></small></td></tr>
<?php endif; ?>
<?php endforeach; ?>
</tbody></table></div>
<?php if(!$rows): ?><p class="muted">Nessun dato per i filtri selezionati.</p><?php endif; ?>
<?php if($total>100): ?><div class="page-actions setup-next"><?php if($page>1): ?><a class="button secondary" href="<?= e($link(['page'=>$page-1])) ?>">Precedente</a><?php endif; ?><span>Pagina <?= e($page) ?> / <?= e((int)ceil($total/100)) ?></span><?php if($offset+100<$total): ?><a class="button secondary" href="<?= e($link(['page'=>$page+1])) ?>">Successiva</a><?php endif; ?></div><?php endif; ?>
</section>
<?php if($groups): ?>
<section class="panel setup-next"><details><summary>Riepilogo per regia e canale (filtri correnti)</summary>
<div class="table-wrap setup-next"><table class="report-table"><thead><tr><th>Regia</th><th>Canale</th><th><?= $view==='sessions'?'Sessioni':'Eventi' ?></th><?php if($view==='sessions'): ?><th>Tempo osservato</th><th>Bitrate medio (kb/s)</th><th>Riconnessioni</th><?php else: ?><th>Start e stop verificati</th><th>Errori / incerti</th><?php endif; ?></tr></thead><tbody>
<?php foreach(array_slice($groups,0,100) as $g): ?><tr><td><?= e($g['regia']) ?></td><td><?= e($g['channel']??'Non associato') ?></td><td><?= e($g['total']) ?></td><?php if($view==='sessions'): ?><td><?= e(reportDuration((int)$g['seconds'])) ?></td><td><?= (int)$g['bitrate_n']>0?e($numeric((float)$g['bitrate_sum']/(int)$g['bitrate_n'],0)):'—' ?></td><td><?= e($g['reconnects']) ?></td><?php else: ?><td><?= e($g['completed']) ?></td><td><?= e($g['uncertain']) ?></td><?php endif; ?></tr><?php endforeach; ?>
</tbody></table></div><?php if(count($groups)>100): ?><p class="hint">Visualizzati i primi 100 gruppi; restringi i filtri.</p><?php endif; ?>
</details></section><?php endif; ?>
<?php if(isAdmin($user)): ?>
<section class="panel setup-next" id="conservazione"><h2>Conservazione telemetria</h2><p class="hint">Riguarda solo gli aggregati delle sessioni OBS concluse o non più osservate. Eventi, esiti dello scheduler e registri dei comandi esistenti non vengono cancellati. La pulizia del cron elimina al massimo 500 aggregati per passaggio.</p>
<form method="post" class="report-retention"><?= csrfField() ?><label>Conserva aggregati<select name="days"><?php foreach(REPORT_RETENTION as $d): ?><option value="<?= e($d) ?>" <?= (int)$settings['retention_days']===$d?'selected':'' ?>><?= e($d) ?> giorni</option><?php endforeach; ?></select></label><button name="action" value="retention" data-confirm="Salvare la durata di conservazione? Il cron eliminerà gli aggregati oltre il limite.">Salva</button></form>
<form method="post" class="setup-actions setup-next"><?= csrfField() ?><button class="secondary" name="action" value="cleanup" data-confirm="Eliminare ora i soli aggregati oltre la conservazione impostata?">Esegui pulizia</button><span class="muted">Ultima pulizia: <?= e($at($settings['last_cleanup'])) ?></span></form>
</section><?php endif; ?>
<?php pageEnd(); ?>
