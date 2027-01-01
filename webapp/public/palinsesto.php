<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/multiview.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/view.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/youtube_chat_view.php';
requireAccountsSchema();sessionInit();$user=requireUser();ensureObsSchema();ensureYoutubeSchema();
$zone=new DateTimeZone($cfg['timezone']);$now=time();$error=(string)($_SESSION['schedule_error']??'');$notice=(string)($_SESSION['schedule_notice']??'');unset($_SESSION['schedule_notice'],$_SESSION['schedule_error']);
$agents=q('SELECT a.id,a.label,a.hostname,a.last_seen,s.revision,s.ack_revision,s.synced_at,s.enabled FROM sc_agents a LEFT JOIN sc_schedule_state s ON s.agent_id=a.id WHERE a.revoked_at IS NULL ORDER BY a.label,a.id')->fetchAll();
$byId=array_column($agents,null,'id');
$selected=$_GET['regia']??'all';if(!is_string($selected)||($selected!=='all'&&!isset($byId[$selected])))$selected='all';
$edit=null;$copy=null;$showArchived=($_GET['archivio']??'')==='1';
if(scheduleId($_GET['edit']??null)){
    $edit=q('SELECT * FROM sc_schedule_events WHERE id=? AND canceled=0',[$_GET['edit']])->fetch()?:null;
    if($edit&&isset($byId[$edit['agent_id']]))$selected=$edit['agent_id'];else $edit=null;
}
if(scheduleId($_GET['copy']??null)){
    $copy=q('SELECT * FROM sc_schedule_events WHERE id=?',[$_GET['copy']])->fetch()?:null;
    if($copy&&isset($byId[$copy['agent_id']])&&(schedulePast($copy,$now)||q("SELECT event_id FROM sc_schedule_results WHERE event_id=? AND revision=? AND phase='close' AND observed_at<?",[$copy['id'],$copy['revision'],$copy['close_at']])->fetchColumn())){
        $selected=$copy['agent_id'];$edit=null;
    }else $copy=null;
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
    $action=field('action');$agent=field('agent');$id=field('id');$expected=field('revision');$selected=$agent;$ytLocked=false;$showAt=null;$showId=null;
    try{
        if(!scheduleId($agent)||!isset($byId[$agent]))throw new DomainException('Regia non valida.');
        ytLock();$ytLocked=true;$db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!canManageRegies($actor))throw new DomainException('Operazione non autorizzata.');
        if(!q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL FOR UPDATE',[$agent])->fetchColumn())throw new DomainException('Regia revocata.');
        $now=time();$existing=null;
        if(in_array($action,['edit','cancel','cancel_series','yt_link','archive','unarchive'],true)){
            if(!scheduleId($id))throw new DomainException('Evento non valido.');
            $existing=q('SELECT * FROM sc_schedule_events WHERE id=? AND agent_id=? FOR UPDATE',[$id,$agent])->fetch();
            if(!$existing||(!in_array($action,['archive','unarchive'],true)&&$existing['canceled'])||(string)$existing['revision']!==$expected)throw new DomainException('Evento modificato o annullato. Ricarica il palinsesto.');
            if(!in_array($action,['archive','unarchive'],true)&&q("SELECT event_id FROM sc_schedule_results WHERE event_id=? AND revision=? AND phase='start' LIMIT 1",[$id,$existing['revision']])->fetchColumn())
                throw new DomainException('Evento già eseguito o con tentativo di avvio registrato: crea una nuova occorrenza.');
            $activeOverride=overrideDecode(overrideState($agent)['current_json']??null);
            if(($activeOverride&&$activeOverride['event_id']===$id)||q("SELECT id FROM sc_override_commands WHERE event_id=? AND status='queued' AND expires_at>?",[$id,$now])->fetchColumn())throw new DomainException('Evento riservato da un override: risolvi prima il controllo manuale.');
            if($action==='cancel_series'&&($activeOverride||q("SELECT id FROM sc_override_commands WHERE agent_id=? AND status='queued' AND expires_at>?",[$agent,$now])->fetchColumn()))throw new DomainException('Override in corso sulla regia: risolvilo prima di annullare una serie.');
            if(!in_array($action,['archive','unarchive'],true)&&(int)$existing['prepare_at']<=$now+300)throw new DomainException('Evento troppo vicino o in esecuzione. Non si può modificare a meno di 5 minuti dalla preparazione.');
        }
        if($action==='archive'||$action==='unarchive'){
            if($action==='archive')scheduleArchive($existing,$now);
            else q('DELETE FROM sc_schedule_archive WHERE event_id=?',[$id]);
            scheduleBump($agent);audit('user:'.$actor['id'],'schedule.'.$action,$id);
            $notice=$action==='archive'?'Evento rimosso dalla vista del palinsesto; storico e diretta YouTube conservati.':'Evento ripristinato nella vista del palinsesto.';
            $showAt=(int)$existing['start_at'];$showId=$action==='unarchive'?$id:null;
        }elseif($action==='yt_link'){
            if($existing['series_id']!==null)throw new DomainException('La creazione immediata è disponibile per gli eventi singoli.');
            $job=ytJob($id);if(!$job)throw new DomainException('Nessuna diretta YouTube associata.');
            // Commit the authorization check before any external HTTP; keep the advisory lock.
            audit('user:'.$user['id'],'youtube.link_requested',$id);
            $db->commit();
            $notice=ytProcessOne($id);
            $showAt=(int)$existing['start_at'];$showId=$id;
            ytUnlock();$ytLocked=false;
            $_SESSION['schedule_notice']=$notice;
            redirect('palinsesto.php?regia='.$agent.'&from='.scheduleDate($showAt,'Y-m-d').'#event-'.$showId);
        }elseif($action==='cancel'||$action==='cancel_series'){
            if($action==='cancel_series'&&$existing['series_id']!==null){
                $affected=q('SELECT id FROM sc_schedule_events WHERE agent_id=? AND series_id=? AND canceled=0 AND prepare_at>=? AND prepare_at>?',[$agent,$existing['series_id'],$existing['prepare_at'],$now+300])->fetchAll(PDO::FETCH_COLUMN);
                foreach($affected as $eventId){
                    if(q("SELECT r.event_id FROM sc_schedule_results r JOIN sc_schedule_events e ON e.id=r.event_id AND e.revision=r.revision WHERE r.event_id=? AND r.phase='start' LIMIT 1",[$eventId])->fetchColumn())
                        throw new DomainException('La serie contiene un evento già eseguito anticipatamente: annulla solo le occorrenze non eseguite.');
                    ytQueueCancel($eventId);
                }
                q('UPDATE sc_schedule_events SET canceled=1,revision=revision+1,modified_at=UTC_TIMESTAMP() WHERE agent_id=? AND series_id=? AND canceled=0 AND prepare_at>=? AND prepare_at>?',[$agent,$existing['series_id'],$existing['prepare_at'],$now+300]);
            }else{ytQueueCancel($id);q('UPDATE sc_schedule_events SET canceled=1,revision=revision+1,modified_at=UTC_TIMESTAMP() WHERE id=?',[$id]);}
            scheduleBump($agent);audit('user:'.$user['id'],'schedule.cancel',$id);
            $notice='Annullamento salvato; verifica la conferma di sincronizzazione della regia.';
        }elseif($action==='create'||$action==='edit'){
            $title=trim(field('title'));$profile=field('profile');$collection=field('collection');
            if($title===''||strlen($title)>200||!preg_match('//u',$title)||preg_match('/[\x00-\x1f\x7f]/',$title))throw new DomainException('Titolo non valido (massimo 200 byte).');
            $catalog=catalogForAgent($agent);
            if(!obsNameValid($profile)||!in_array($profile,$catalog['profiles']['names']??[],true)||
               !obsNameValid($collection)||!in_array($collection,$catalog['collections']['names']??[],true))
                throw new DomainException('Seleziona un profilo e una raccolta dal catalogo memorizzato della regia.');
            $template=null;$job=$action==='edit'?ytJob($id):null;
            if($job){
                $template=ytTemplate($job['template_id']);
            }elseif(field('youtube_template')!==''){
                $template=ytTemplate(field('youtube_template'));
                if(!$template||$template['archived'])throw new DomainException('Modello YouTube non valido o archiviato.');
            }
            if($template){
                if($template['agent_id']!==$agent||$template['profile_name']!==$profile)throw new DomainException('Seleziona il profilo OBS associato al modello YouTube.');
                ytText($title,100,'Titolo YouTube');
            }
            $duration=scheduleInt(field('duration'),1,1440,'Durata');
            $prep=scheduleInt(field('prep'),2,120,'Anticipo preparazione');
            $lead=scheduleInt(field('lead'),0,60,'Anticipo streaming');
            $tail=scheduleInt(field('tail'),0,120,'Ritardo stop');
            $close=scheduleInt(field('close'),1,120,'Ritardo chiusura');
            $closeObs=field('close_obs')==='1'?1:0;
            $weekdays=$_POST['weekdays']??[];
            if(!is_array($weekdays)||!array_is_list($weekdays)||count($weekdays)>7)throw new DomainException('Giorni settimana non validi.');
            $dates=scheduleOccurrences(field('start'),$action==='edit'?'none':field('repeat'),field('until'),$zone,$weekdays);
            $current=q('SELECT id,title,prepare_at,close_at FROM sc_schedule_events WHERE agent_id=? AND canceled=0 AND close_at>=? ORDER BY prepare_at',[$agent,$now-60])->fetchAll();
            if($action==='create'&&(int)q('SELECT COUNT(*) FROM sc_schedule_events WHERE agent_id=? AND close_at>=?',[$agent,$now-2*86400])->fetchColumn()+count($dates)>950)
                throw new DomainException('Limite di 950 record recenti/futuri per regia raggiunto (inclusi annullati).');
            if(count($current)+count($dates)-($action==='edit'?1:0)>500)throw new DomainException('Massimo 500 eventi futuri per regia.');
            $series=$action==='create'&&field('repeat')!=='none'?randomToken(16):null;$pending=[];
            foreach($dates as $date){
                $times=scheduleTimes($date,$duration,$prep,$lead,$tail,$close);
                if($times['prepare_at']<=$now+300||$date>$now+366*86400)throw new DomainException('Programma con almeno 5 minuti di anticipo dalla preparazione, entro un anno.');
                foreach(array_merge($current,$pending) as $other){
                    if($action==='edit'&&($other['id']??null)===$id)continue;
                    if(scheduleOverlap($times,$other))throw new DomainException('Sovrapposizione con '.$other['title'].' del '.scheduleDate((int)$other['prepare_at']).'. Considera preparazione, stop, chiusura e margine di 1 minuto.');
                }
                if($template)ytCheckSlot($template,$times,$action==='edit'?$id:'');
                $pending[]=$times+['title'=>$title];
            }
            foreach($pending as $t){
                $params=[$title,$profile,$collection,$t['start_at'],$t['end_at'],$t['prepare_at'],$t['stream_at'],$t['stop_at'],$t['close_at'],$closeObs];
                if($action==='edit'){
                    q('UPDATE sc_schedule_events SET title=?,profile_name=?,collection_name=?,start_at=?,end_at=?,prepare_at=?,stream_at=?,stop_at=?,close_at=?,close_obs=?,revision=revision+1,modified_at=UTC_TIMESTAMP() WHERE id=?',array_merge($params,[$id]));
                    if($job)ytQueueEdit($id);
                    elseif($template)ytCreateJob($id,$template);
                }else{
                    $eventId=randomToken(16);
                    q('INSERT INTO sc_schedule_events(id,agent_id,series_id,title,profile_name,collection_name,start_at,end_at,prepare_at,stream_at,stop_at,close_at,close_obs,modified_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP())',array_merge([$eventId,$agent,$series],$params));
                    if($template)ytCreateJob($eventId,$template);
                }
            }
            scheduleBump($agent);audit('user:'.$user['id'],'schedule.'.$action,$id!==''?$id:($series??$agent));
            $notice=count($pending).' evento/i salvati; attendi la conferma di sincronizzazione.';
            if($template&&$action==='create'&&$series===null)$notice='Evento singolo salvato. Il cron creerà il link al prossimo passaggio; puoi anche usare Crea link ora.';
            $showAt=(int)$pending[0]['start_at'];$showId=$action==='edit'?$id:(count($pending)===1?$eventId:null);
        }else throw new DomainException('Azione non valida.');
        $db->commit();ytUnlock();$ytLocked=false;$_SESSION['schedule_notice']=$notice;redirect('palinsesto.php?regia='.$agent.($showAt!==null?'&from='.scheduleDate($showAt,'Y-m-d'):'').($showId?'#event-'.$showId:''));
    }catch(DomainException $ex){if($db->inTransaction())$db->rollBack();$error=$ex->getMessage();if(!isset($byId[$selected]))$selected=$agents[0]['id']??'';if(isset($existing)&&$existing&&$action==='edit')$edit=$existing;}
    catch(Throwable $ex){if($db->inTransaction())$db->rollBack();throw $ex;}
    finally{if($ytLocked)ytUnlock();}
}
$range=in_array($_GET['range']??'7',['1','7','30'],true)?(int)($_GET['range']??7):7;
$from=$_GET['from']??scheduleDate(time(),'Y-m-d');if(!is_string($from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from))$from=scheduleDate(time(),'Y-m-d');
$base=DateTimeImmutable::createFromFormat('!Y-m-d',$from,$zone);
if(!$base||$base->format('Y-m-d')!==$from){$from=scheduleDate(time(),'Y-m-d');$base=DateTimeImmutable::createFromFormat('!Y-m-d',$from,$zone);}
$fromAt=$base->getTimestamp();$untilAt=$base->modify('+'.$range.' days')->getTimestamp();
$rows=q('SELECT ev.*,ar.archived_at,rr.request_id IS NOT NULL AS retry_only FROM sc_schedule_events ev JOIN sc_agents a ON a.id=ev.agent_id AND a.revoked_at IS NULL LEFT JOIN sc_schedule_archive ar ON ar.event_id=ev.id LEFT JOIN sc_schedule_retries rr ON rr.event_id=ev.id AND rr.revision=ev.revision WHERE ev.start_at<? AND ev.end_at>=?'.($selected==='all'?'':' AND ev.agent_id=?').($showArchived?'':' AND ar.event_id IS NULL').' ORDER BY ev.start_at,ev.id',
    array_merge([$untilAt,$fromAt],$selected==='all'?[]:[$selected]))->fetchAll();
$results=[];$ytRows=[];$overrides=[];
foreach(q("SELECT agent_id,current_json FROM sc_override_state WHERE current_json IS NOT NULL")->fetchAll() as $o)if($active=overrideDecode($o['current_json']))$overrides[$active['event_id']]=$active;
if($rows){
    $ids=array_column($rows,'id');
    $ytRows=array_column(q('SELECT j.event_id,j.status,j.broadcast_id,j.message,j.remote_status,j.remote_checked_at,j.chat_enabled,j.chat_confirmed_at,t.label,t.privacy,t.made_for_kids FROM sc_yt_jobs j JOIN sc_yt_templates t ON t.id=j.template_id WHERE j.event_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll(),null,'event_id');
    foreach(q('SELECT * FROM sc_schedule_results WHERE event_id IN ('.implode(',',array_fill(0,count($ids),'?')).')',$ids)->fetchAll() as $r)
        $results[$r['event_id']][$r['revision']][$r['phase']]=$r;
}
$catalog=isset($byId[$selected])?catalogForAgent($selected):[];
$ytOptions=isset($byId[$selected])?ytTemplateOptions($selected):[];
$editJob=$edit?ytJob($edit['id']):null;
$copyJob=$copy?ytJob($copy['id']):null;
$copyTemplate=$copyJob?ytTemplate($copyJob['template_id']):null;
$copyTemplateAvailable=$copyTemplate&&in_array($copyTemplate['id'],array_column($ytOptions,'id'),true);
$prefill=$edit??$copy;
$editTemplate=$editJob?ytTemplate($editJob['template_id']):null;
$st=$byId[$selected]??null;
$syncOk=$st&&$st['synced_at']&&($st['ack_revision']!==null&&(int)$st['ack_revision']===(int)$st['revision'])&&strtotime($st['synced_at'].' UTC')>=time()-75;
$posted=$_SERVER['REQUEST_METHOD']==='POST'&&in_array(field('action'),['create','edit'],true);
$formValue=static fn(string $name,$fallback)=>$posted?field($name):(string)$fallback;
pageStart('Palinsesto',true);
?>
<div class="heading"><div><h1>Palinsesto</h1><p>Programmazione OBS / YouTube · Fuso <?= e($cfg['timezone']) ?></p></div><a class="button secondary" href="palinsesto.php?regia=<?= e($selected) ?>&amp;from=<?= e($from) ?>&amp;range=<?= $range ?><?= $showArchived?'&amp;archivio=1':'' ?>">Aggiorna</a></div>
<?php notice($error);notice($notice,'success'); ?>
<?php if(!$agents): ?><section class="panel"><p>Associa una regia prima di creare il palinsesto.</p></section><?php else: ?>
<section class="panel">
<form method="get" class="schedule-filters">
<label>Regia<select name="regia"><option value="all" <?= $selected==='all'?'selected':'' ?>>Tutte le regie</option><?php foreach($agents as $a): ?><option value="<?= e($a['id']) ?>" <?= $a['id']===$selected?'selected':'' ?>><?= e($a['label']) ?></option><?php endforeach; ?></select></label>
<label>Dal<input name="from" type="date" value="<?= e($from) ?>" required></label>
<label>Vista<select name="range"><?php foreach([1=>'Giorno',7=>'Settimana',30=>'30 giorni'] as $k=>$label): ?><option value="<?= $k ?>" <?= $range===$k?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
<label class="schedule-check"><input type="checkbox" name="archivio" value="1" <?= $showArchived?'checked':'' ?>> Includi rimossi</label><button>Mostra</button></form>
<?php if($selected!=='all'): ?><p><span class="badge <?= $syncOk?'online':'stale' ?>"><?= $syncOk?'Palinsesto confermato':'Sincronizzazione da verificare' ?></span> · <?= $st&&$st['synced_at']?e('Ultimo sync '.localDate($st['synced_at'])):'Mai sincronizzato' ?> · <?= !empty($st['enabled'])?'Consenso AUTO attivo (ultimo sync)':'Nuovi avvii non abilitati' ?></p><?php else: ?><p class="muted">Vista unificata. Seleziona una regia per creare un evento e verificarne la sincronizzazione.</p><?php endif; ?>
<p class="hint">Le modifiche sono effettive sulla macchina solo dopo il sync. Se la regia è offline può eseguire il piano precedente per un massimo di 24 ore dall’ultimo sync; per annullamenti urgenti intervieni localmente.</p>
</section>
<?php if(canManageRegies($user)&&isset($byId[$selected])): ?>
<section class="panel setup-next"><div class="section-head"><h2><?= $edit?'Modifica singola occorrenza':($copy?'Riprogramma evento':'Nuovo evento') ?></h2><?php if($edit||$copy): ?><a href="palinsesto.php?regia=<?= e($selected) ?>">Annulla</a><?php endif; ?></div>
<?php if(empty($catalog['profiles']['names'])||empty($catalog['collections']['names'])): ?><p class="notice">Apri OBS sulla regia per rilevare profili e raccolte scene; quindi aggiorna questa pagina.</p><?php else: ?>
<form method="post" class="schedule-form"><?= csrfField() ?><input type="hidden" name="action" value="<?= $edit?'edit':'create' ?>"><input type="hidden" name="agent" value="<?= e($selected) ?>">
<?php if($edit): ?><input type="hidden" name="id" value="<?= e($edit['id']) ?>"><input type="hidden" name="revision" value="<?= e($edit['revision']) ?>"><?php endif; ?>
<?php if($copy): ?><p class="notice schedule-wide">Nuova occorrenza con nuovo ID: scegli la data. Il vecchio evento e i relativi esiti restano nello storico.<?= $copyJob?' Se scegli un modello YouTube verrà creato un nuovo broadcast/link; quello precedente non cambia.':'' ?><?= $copyJob&&!$copyTemplateAvailable?' Modello originale non disponibile: verifica la destinazione prima di salvare.':'' ?></p><?php endif; ?>
<?php if(!$editTemplate): ?>
<label class="schedule-wide">Modello YouTube<select name="youtube_template" id="youtube-template"><option value="">Solo OBS (nessuna diretta YouTube)</option><?php foreach($ytOptions as $t): ?><option value="<?= e($t['id']) ?>" data-profile="<?= e($t['profile_name']) ?>" data-title="<?= e($t['default_title']) ?>" <?= $formValue('youtube_template',($copyTemplateAvailable?$copyTemplate['id']:''))===$t['id']?'selected':'' ?>><?= e($t['label'].' · '.$t['channel_title'].' · '.$t['profile_name'].' · Chat: '.ytChatLabel(ytChatDefault($t))) ?></option><?php endforeach; ?></select></label>
<?php elseif($editTemplate): ?><p class="hint schedule-wide">Modello YouTube: <?= e($editTemplate['label']) ?> · Il broadcast verrà aggiornato dal worker.</p><?php endif; ?>
<label class="schedule-wide">Titolo<input name="title" id="schedule-title" maxlength="200" value="<?= e($formValue('title',$prefill['title']??'')) ?>" required></label>
<label>Inizio evento<input name="start" type="datetime-local" value="<?= e($formValue('start',$edit?scheduleDate((int)$edit['start_at'],'Y-m-d\TH:i'):scheduleDate(time()+max(3600,$copy?(int)$copy['start_at']-(int)$copy['prepare_at']+600:3600),'Y-m-d\TH:i'))) ?>" required></label>
<label>Durata (minuti)<input name="duration" type="number" min="1" max="1440" value="<?= e($formValue('duration',$prefill?((int)$prefill['end_at']-(int)$prefill['start_at'])/60:60)) ?>" required></label>
<label>Profilo OBS<select name="profile" id="schedule-profile" required><option value="">Scegli un profilo</option><?php foreach($catalog['profiles']['names'] as $v): ?><option value="<?= e($v) ?>" <?= $formValue('profile',$prefill['profile_name']??'')===$v?'selected':'' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
<label>Raccolta scene<select name="collection" required><option value="">Scegli una raccolta</option><?php foreach($catalog['collections']['names'] as $v): ?><option value="<?= e($v) ?>" <?= $formValue('collection',$prefill['collection_name']??'')===$v?'selected':'' ?>><?= e($v) ?></option><?php endforeach; ?></select></label>
<label>Apri e prepara (min prima)<input name="prep" type="number" min="2" max="120" value="<?= e($formValue('prep',$prefill?((int)$prefill['start_at']-(int)$prefill['prepare_at'])/60:10)) ?>" required></label>
<label>Start streaming (min prima)<input name="lead" type="number" min="0" max="60" value="<?= e($formValue('lead',$prefill?((int)$prefill['start_at']-(int)$prefill['stream_at'])/60:1)) ?>" required></label>
<label>Stop streaming (min dopo la fine)<input name="tail" type="number" min="0" max="120" value="<?= e($formValue('tail',$prefill?((int)$prefill['stop_at']-(int)$prefill['end_at'])/60:1)) ?>" required></label>
<label>Chiudi OBS (min dopo stop)<input name="close" type="number" min="1" max="120" value="<?= e($formValue('close',$prefill?((int)$prefill['close_at']-(int)$prefill['stop_at'])/60:2)) ?>" required></label>
<label class="schedule-wide schedule-check"><input name="close_obs" type="checkbox" value="1" <?= $formValue('close_obs',!$prefill||$prefill['close_obs']?'1':'0')==='1'?'checked':'' ?>> Chiudi OBS solo se aperto dallo scheduler per questo evento</label>
<?php if(!$edit): ?><label>Ripetizione<select name="repeat"><?php foreach(['none'=>'Evento singolo','daily'=>'Ogni giorno','weekly'=>'Ogni settimana (giorni scelti)','monthly'=>'Ogni mese (stesso giorno del mese)'] as $k=>$label): ?><option value="<?= e($k) ?>" <?= $formValue('repeat','none')===$k?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
<label>Ripeti fino al (se ricorrente)<input name="until" type="date" value="<?= e($formValue('until','')) ?>"></label>
<fieldset class="schedule-wide schedule-weekdays"><legend>Giorni della settimana (solo ripetizione settimanale; vuoto = giorno iniziale)</legend>
<?php foreach([1=>'Lun',2=>'Mar',3=>'Mer',4=>'Gio',5=>'Ven',6=>'Sab',7=>'Dom'] as $day=>$name): ?><label class="schedule-check"><input type="checkbox" name="weekdays[]" value="<?= $day ?>" <?= $posted&&is_array($_POST['weekdays']??null)&&in_array((string)$day,$_POST['weekdays'],true)?'checked':'' ?>> <?= e($name) ?></label><?php endforeach; ?>
</fieldset><?php endif; ?>
<p class="hint schedule-wide">Controlla la destinazione del profilo OBS. Con un modello YouTube, l’evento viene consegnato all’agent solo dopo la preparazione del broadcast. Auto start può andare in diretta appena arriva il segnale OBS, anche prima dell’orario nominale: usa l’anticipo per la sigla. La sequenza scene resta a Advanced Scene Switcher. Per gli eventi singoli YouTube crea il link senza attendere l’orizzonte di 14 giorni. Le ricorrenze vengono materializzate fino al termine scelto (max 180 giorni).</p>
<button><?= $edit?'Salva occorrenza':'Crea evento/i' ?></button></form><?php endif; ?>
</section><?php endif; ?>
<section class="panel setup-next"><h2>Eventi programmati</h2>
<?php if(!$rows): ?><p class="muted">Nessun evento nel periodo selezionato.</p><?php endif; ?>
<div class="schedule-list"><?php foreach($rows as $r):
$phases=$results[$r['id']][$r['revision']]??[];$yj=$ytRows[$r['id']]??null;
$activeOverride=$overrides[$r['id']]??null;
$consumedEarly=isset($phases['start'])&&(int)$phases['start']['observed_at']<(int)$r['stream_at'];
$past=schedulePast($r,time());$archived=$r['archived_at']!==null;
$canEdit=canManageRegies($user)&&!$archived&&!$activeOverride&&!$r['canceled']&&!isset($phases['start'])&&(int)$r['prepare_at']>time()+300;
?>
<article class="schedule-event" id="event-<?= e($r['id']) ?>"><div class="section-head"><div><h3><?= e($r['title']) ?></h3><p><?= e(scheduleDate((int)$r['start_at']).' – '.scheduleDate((int)$r['end_at'])) ?><?= $r['series_id']?' · Ricorrente':'' ?></p></div>
<span class="badge <?= $r['canceled']?'revoked':(isset($phases['stop'])&&$phases['stop']['outcome']==='ok'?'online':'stale') ?>"><?= $r['canceled']?'Annullato':(isset($phases['stop'])&&$phases['stop']['outcome']==='ok'?'Stop verificato':((int)$r['close_at']<time()?'Verifica esiti':'Programmato')) ?></span></div>
<?php if($archived): ?><p><span class="badge revoked">Rimosso dal palinsesto</span></p><?php endif; ?>
<?php if(!empty($r['retry_only'])): ?><p><span class="badge stale">Tentativo di recupero · rev. <?= e((int)$r['revision']) ?></span><?php if(!$activeOverride&&!isset($phases['start'])): ?> · Attende autorizzazione locale; nessun avvio automatico.<?php endif; ?></p><?php endif; ?>
<?php if($consumedEarly): ?><p><span class="badge stale">Occorrenza già intervenuta anticipatamente: non ripartirà alla data originale</span></p><?php endif; ?>
<?php if($activeOverride): ?><p><span class="badge stale">OVERRIDE ATTIVO · <?= e(OVERRIDE_MODES[$activeOverride['mode']]) ?></span></p><?php endif; ?>
<p class="muted"><a href="palinsesto.php?regia=<?= e($r['agent_id']) ?>&amp;from=<?= e($from) ?>"><?= e($byId[$r['agent_id']]['label']??'Regia') ?></a> · <?= e($r['profile_name']) ?> · <?= e($r['collection_name']) ?></p>
<?php if($yj): ?><p><span class="badge <?= $yj['status']==='ready'?'online':'stale' ?>">YouTube · <?= e(YT_LABELS[$yj['status']]??$yj['status']) ?></span> <?= e($yj['label']) ?><?php if($yj['remote_status']): ?> · <?= e($yj['remote_status']) ?><?php endif; ?><?php if($yj['message']): ?> · <?= e($yj['message']) ?><?php endif; ?></p>
<?php if(!$r['canceled']&&$yj['broadcast_id']&&in_array($yj['status'],['staged','ready'],true)): ?>
<?php $watch='https://www.youtube.com/watch?v='.$yj['broadcast_id']; ?>
<div class="yt-share"><label>Link YouTube <span class="muted">(<?= e(['private'=>'privata, accesso limitato','unlisted'=>'non in elenco','public'=>'pubblica'][$yj['privacy']]??$yj['privacy']) ?>)</span><input readonly value="<?= e($watch) ?>"></label><button class="secondary" type="button" data-copy-link="<?= e($watch) ?>">Copia link</button><a class="button secondary" href="<?= e($watch) ?>" target="_blank" rel="noopener noreferrer">Apri</a></div>
<?php elseif($yj['broadcast_id']&&!$r['canceled']): ?><p class="hint">Link esistente: completa o verifica la sincronizzazione prima di diffonderlo.</p><?php endif; ?>
<?php ytChatPanel($yj+['canceled'=>$r['canceled']],$user,'schedule'); ?>
<?php if($canEdit&&$r['series_id']===null&&$yj['status']==='queued'): ?><form method="post" class="schedule-actions"><?= csrfField() ?><input type="hidden" name="agent" value="<?= e($r['agent_id']) ?>"><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="revision" value="<?= e($r['revision']) ?>"><button name="action" value="yt_link">Crea / aggiorna link ora</button></form><?php endif; ?>
<?php endif; ?>
<div class="schedule-phases"><?php foreach(['prepare'=>'prepare_at','start'=>'stream_at','stop'=>'stop_at','close'=>'close_at'] as $phase=>$key):
$res=$phases[$phase]??null; ?>
<div><small><?= e(SCHEDULE_PHASES[$phase]) ?></small><strong><?= e(scheduleDate((int)$r[$key],'d/m H:i')) ?></strong>
<span class="badge <?= $res?($res['outcome']==='ok'?'online':($res['outcome']==='skipped'?'offline':'stale')):'waiting' ?>"><?= $res?e(SCHEDULE_RESULTS[$res['outcome']]):'In attesa' ?></span>
<?php if($res): ?><small><?= e(SCHEDULE_CODES[$res['code']]??$res['code']) ?> · <?= e(scheduleDate((int)$res['observed_at'],'H:i:s')) ?></small><?php endif; ?></div><?php endforeach; ?></div>
<?php foreach(($results[$r['id']]??[]) as $oldRevision=>$oldPhases): if((int)$oldRevision===(int)$r['revision'])continue; ?>
<p class="notice">Esiti della revisione precedente <?= e((int)$oldRevision) ?>: <?php foreach($oldPhases as $phase=>$res): ?><?= e(SCHEDULE_PHASES[$phase].' — '.SCHEDULE_RESULTS[$res['outcome']].' ('.scheduleDate((int)$res['observed_at']).')') ?> · <?php endforeach; ?>verifica eventuale esecuzione del vecchio piano.</p>
<?php endforeach; ?>
<?php if(!$r['canceled']&&!$archived&&(!$past||$activeOverride||(isset($phases['start'])&&$phases['start']['outcome']==='ok'&&!isset($phases['stop'])))): ?><div class="schedule-actions"><a class="button secondary" href="override.php?event=<?= e($r['id']) ?>">Override / controllo evento</a></div><?php endif; ?>
<?php if($canEdit): ?><div class="schedule-actions"><a class="button secondary" href="palinsesto.php?regia=<?= e($r['agent_id']) ?>&amp;edit=<?= e($r['id']) ?>">Modifica</a>
<form method="post"><?= csrfField() ?><input type="hidden" name="agent" value="<?= e($r['agent_id']) ?>"><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="revision" value="<?= e($r['revision']) ?>"><button class="danger" name="action" value="cancel" data-confirm="Annullare questa occorrenza? Verifica poi il sync dell’agent.">Annulla</button>
<?php if($r['series_id']): ?><button class="ghost" name="action" value="cancel_series" data-confirm="Annullare questa e le successive occorrenze future modificabili?">Annulla successive</button><?php endif; ?></form></div><?php endif; ?>
<?php if(canManageRegies($user)&&($past||$consumedEarly&&isset($phases['close']))&&!$activeOverride): ?><div class="schedule-actions"><a class="button secondary" href="palinsesto.php?regia=<?= e($r['agent_id']) ?>&amp;copy=<?= e($r['id']) ?>">Riprogramma</a>
<?php if($past): ?><form method="post"><?= csrfField() ?><input type="hidden" name="agent" value="<?= e($r['agent_id']) ?>"><input type="hidden" name="id" value="<?= e($r['id']) ?>"><input type="hidden" name="revision" value="<?= e($r['revision']) ?>"><?php if($archived): ?><button class="secondary" name="action" value="unarchive">Mostra di nuovo</button><?php else: ?><button class="danger" name="action" value="archive" data-confirm="Rimuovere l’evento dalla vista? Lo storico e il video YouTube rimangono invariati.">Rimuovi</button><?php endif; ?></form><?php endif; ?></div><?php endif; ?>
</article><?php endforeach; ?></div></section><?php endif; ?>
<?php pageEnd(); ?>
