<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/multiview.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireUser();ensureObsSchema();ensureYoutubeSchema();
$error=(string)($_SESSION['yt_error']??'');$notice=(string)($_SESSION['yt_notice']??'');unset($_SESSION['yt_error'],$_SESSION['yt_notice']);
$cronKey='';$remote=[];$remoteChannel='';
$s=ytSettings();
$channel=$_GET['channel']??'';if(!ytId($channel,64))$channel='';
$agent=$_GET['agent']??'';if(!scheduleId($agent))$agent='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
    $action=field('action');
    if(in_array($action,['settings','connect','cron_key','reconcile','reset_uncertain'],true)&&!isAdmin($user)){http_response_code(403);exit('Accesso amministratore richiesto.');}
    try{
        $db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!canManageRegies($actor)||(in_array($action,['settings','connect','cron_key','reconcile','reset_uncertain'],true)&&!isAdmin($actor)))throw new DomainException('Operazione non autorizzata.');
        $db->commit();
        if($action==='run'){$notice=ytRun();}
        elseif($action==='create_link'){$notice=ytRun(field('id'));}
        elseif($action==='replay') {ytLock();try{$notice=ytReplayOne()??'Nessun replay completato da modificare.';}finally{ytUnlock();}}
        else{
            ytLock();
            try{
                $s=ytSettings();
                if($action==='connect'){
                    if(!$s)throw new DomainException('Salva prima il client OAuth.');
                    $state=randomToken();$verifier=randomToken(32);
                    $_SESSION['yt_oauth']=['state'=>$state,'verifier'=>$verifier,'uid'=>(string)$user['id'],'until'=>time()+600,'client'=>$s['client_id']];
                    redirect(ytOAuthUrl($s,$state,$verifier));
                }
                if($action==='sync'||$action==='poll'){
                    $channel=field('channel');
                    if(!ytId($channel,64))throw new DomainException('Canale non valido.');
                    if($action==='sync'){$inv=ytInventory($channel);$notice=count($inv['streams']).' chiavi riutilizzabili, '.count($inv['playlists']).' playlist sincronizzate.';}
                    else{$remote=ytPoll($channel);$remoteChannel=$channel;$notice='Stato dirette aggiornato.';}
                }elseif($action==='settings'){
                    $client=trim(field('client_id'));$secret=trim(field('client_secret'));
                    if(!preg_match('/^[A-Za-z0-9._-]{10,255}$/D',$client)||!str_ends_with($client,'.apps.googleusercontent.com')||($secret!==''&&!preg_match('/^[A-Za-z0-9_-]{10,255}$/D',$secret)))throw new DomainException('Credenziali OAuth non valide.');
                    if(!$s&&$secret==='')throw new DomainException('Inserisci il client secret.');
                    if($s&&$client!==$s['client_id']&&(int)q('SELECT COUNT(*) FROM sc_yt_channels')->fetchColumn()>0)throw new DomainException('Non cambiare client ID mentre esistono canali collegati.');
                    if($s&&$client!==$s['client_id']&&$secret==='')throw new DomainException('Inserisci il nuovo secret.');
                    q('INSERT INTO sc_yt_settings(id,client_id,client_secret) VALUES(1,?,?) ON DUPLICATE KEY UPDATE client_id=VALUES(client_id),client_secret=VALUES(client_secret)',[$client,$secret!==''?ytSeal($secret):$s['client_secret']]);
                    $notice='Credenziali OAuth salvate e cifrate.';audit('user:'.$user['id'],'youtube.settings');
                }elseif($action==='cron_key'){
                    if(!$s)throw new DomainException('Configura prima OAuth.');
                    $cronKey=randomToken();q('UPDATE sc_yt_settings SET cron_hash=? WHERE id=1',[tokenHash($cronKey)]);
                    $notice='Chiave cron rigenerata. Copiala ora; la precedente non è più valida.';audit('user:'.$user['id'],'youtube.cron_key');
                }elseif($action==='template'){
                    $channel=field('channel');$agent=field('agent');$profile=field('profile');$stream=field('stream');$playlist=field('playlist');
                    $c=ytId($channel,64)?q('SELECT * FROM sc_yt_channels WHERE id=?',[$channel])->fetch():false;
                    if(!$c||!scheduleId($agent)||!q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL',[$agent])->fetchColumn())throw new DomainException('Canale o regia non validi.');
                    $inv=ytInventoryStored($c);$catalog=catalogForAgent($agent);
                    if(!ytId($stream)||!in_array($stream,array_column($inv['streams'],'id'),true)||!obsNameValid($profile)||!in_array($profile,$catalog['profiles']['names']??[],true))throw new DomainException('Chiave o profilo OBS non presenti nei cataloghi.');
                    if($playlist!==''&&(!ytId($playlist)||!in_array($playlist,array_column($inv['playlists'],'id'),true)))throw new DomainException('Playlist non valida.');
                    $privacy=field('privacy');$kids=field('kids');
                    if(!in_array($privacy,['private','unlisted','public'],true)||!in_array($kids,['0','1'],true)||field('confirm_mapping')!=='1')throw new DomainException('Conferma visibilità, pubblico e mappatura profilo/chiave.');
                    [$mime,$image]=ytThumb($_FILES['thumbnail']??[]);
                    if(q('SELECT id FROM sc_yt_templates WHERE agent_id=? AND profile_name=? AND archived=0 AND (channel_id<>? OR stream_id<>?) LIMIT 1',[$agent,$profile,$channel,$stream])->fetchColumn())throw new DomainException('Questo profilo è già associato a un’altra chiave in un modello attivo.');
                    $id=randomToken(16);
                    q('INSERT INTO sc_yt_templates(id,label,channel_id,agent_id,profile_name,stream_id,default_title,description,privacy,made_for_kids,dvr,replay_unlisted,playlist_id,thumb_mime,thumbnail) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
                        [$id,ytText(field('label'),100,'Nome modello'),$channel,$agent,$profile,$stream,ytText(field('default_title'),100,'Titolo'),ytText(field('description'),5000,'Descrizione',true),$privacy,(int)$kids,field('dvr')==='1'?1:0,field('replay')==='1'?1:0,$playlist!==''?$playlist:null,$mime,$image]);
                    audit('user:'.$user['id'],'youtube.template',$id);$notice='Modello creato. Selezionalo nel palinsesto della regia.';
                }elseif($action==='archive'){
                    $id=field('id');if(!scheduleId($id))throw new DomainException('Modello non valido.');
                    q('UPDATE sc_yt_templates SET archived=1 WHERE id=?',[$id]);audit('user:'.$user['id'],'youtube.archive',$id);$notice='Modello archiviato. Gli eventi esistenti non cambiano.';
                }elseif($action==='retry'||$action==='reconcile'||$action==='reset_uncertain'){
                    $id=field('id');$j=scheduleId($id)?ytJob($id):null;
                    if(!$j)throw new DomainException('Evento non valido.');
                    if($action==='retry'){
                        if($j['status']!=='error')throw new DomainException('Solo gli errori con esito noto sono ripetibili.');
                        q("UPDATE sc_yt_jobs SET status='queued',message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$id]);$notice='Operazione rimessa in coda.';
                    }else{
                        if($j['status']!=='uncertain'||$j['broadcast_id'])throw new DomainException('Creazione non incerta.');
                        $t=ytTemplate($j['template_id']);$ev=q('SELECT * FROM sc_schedule_events WHERE id=?',[$id])->fetch();
                        if($action==='reconcile'){
                            $video=trim(field('video'));$r=ytRemote(ytAccess($t['channel_id']),$video);
                            if(!$r||($r['snippet']['channelId']??'')!==$t['channel_id']||!in_array(ytLifecycle($r),['created','ready'],true)||($r['snippet']['title']??'')!==$ev['title']||strtotime((string)($r['snippet']['scheduledStartTime']??''))!==(int)$ev['start_at']||
                                !in_array($r['contentDetails']['boundStreamId']??null,[null,'',$t['stream_id']],true))throw new DomainException('Broadcast non corrispondente a canale, titolo, orario o chiave.');
                            q("UPDATE sc_yt_jobs SET broadcast_id=?,operation=?,status='queued',message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$video,$ev['canceled']?'delete':'create',$id]);$notice='Broadcast ritrovato; completamento rimesso in coda.';
                        }else{
                            if(field('verified_absent')!=='1')throw new DomainException('Conferma la verifica in YouTube Studio.');
                            q("UPDATE sc_yt_jobs SET status=?,operation=?,message='',updated_at=UTC_TIMESTAMP() WHERE event_id=?",[$ev['canceled']?'deleted':'queued',$ev['canceled']?'delete':'create',$id]);$notice='Esito verificato e registrato.';
                        }
                    }
                    audit('user:'.$user['id'],'youtube.'.$action,$id);
                }else throw new DomainException('Operazione non valida.');
            }finally{ytUnlock();}
        }
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=ytMessage($e);if(!($e instanceof DomainException||$e instanceof YtHttpError))error_log('StreamControl YouTube: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
    $s=ytSettings();
}
$channels=q('SELECT id,title,inventory,synced_at FROM sc_yt_channels ORDER BY title')->fetchAll();$byChannel=array_column($channels,null,'id');
$agents=q('SELECT id,label FROM sc_agents WHERE revoked_at IS NULL ORDER BY label')->fetchAll();$byAgent=array_column($agents,null,'id');
$channel=isset($byChannel[$channel])?$channel:($channels[0]['id']??'');$agent=isset($byAgent[$agent])?$agent:($agents[0]['id']??'');
$inventory=isset($byChannel[$channel])?ytInventoryStored($byChannel[$channel]):['streams'=>[],'playlists'=>[]];
$catalog=$agent!==''?catalogForAgent($agent):[];
$templates=q('SELECT t.id,t.label,t.default_title,t.privacy,t.profile_name,t.stream_id,t.archived,t.thumb_mime,c.title AS channel_title,a.label AS agent_label FROM sc_yt_templates t JOIN sc_yt_channels c ON c.id=t.channel_id JOIN sc_agents a ON a.id=t.agent_id ORDER BY t.archived,t.label')->fetchAll();
$jobs=q("SELECT j.*,e.title,e.start_at,e.agent_id,e.series_id,e.canceled,t.privacy,t.label AS template_label FROM sc_yt_jobs j JOIN sc_schedule_events e ON e.id=j.event_id JOIN sc_yt_templates t ON t.id=j.template_id WHERE e.end_at>? OR j.status IN ('error','uncertain','working') ORDER BY (j.status IN ('error','uncertain','working')) DESC,e.start_at LIMIT 150",[time()-7*86400])->fetchAll();
pageStart('YouTube',true);
?>
<div class="heading"><div><h1>YouTube Live Manager</h1><p>Canali, modelli e sincronizzazione del palinsesto.</p></div><a class="button secondary" href="palinsesto.php">Palinsesto</a></div>
<?php notice($error);notice($notice,'success'); ?>
<?php if(!extension_loaded('curl')): ?><?php notice('PHP cURL non disponibile: abilitalo prima di collegare Google.'); ?><?php endif; ?>
<?php if(isAdmin($user)): ?>
<section class="panel"><div class="section-head"><h2>Collegamento Google Cloud</h2><span class="badge <?= $s?'online':'offline' ?>"><?= $s?'Configurato':'Da configurare' ?></span></div>
<p class="hint">Redirect URI da autorizzare nelle credenziali OAuth di tipo applicazione web:</p><pre class="secret"><?= e(ytRedirectUri()) ?></pre>
<form method="post" class="schedule-form"><?= csrfField() ?><input type="hidden" name="action" value="settings">
<label>Client ID<input name="client_id" required maxlength="255" value="<?= e($s['client_id']??'') ?>"></label>
<label>Client secret<input name="client_secret" type="password" maxlength="255" autocomplete="new-password" <?= !$s?'required':'' ?> placeholder="<?= $s?'Lascia vuoto per mantenere il secret':'' ?>"></label>
<button>Salva credenziali</button></form>
<?php if($s): ?><form method="post"><?= csrfField() ?><button name="action" value="connect">Collega / riautorizza un canale</button></form><?php endif; ?>
</section>
<?php endif; ?>
<section class="panel setup-next"><h2>Canali YouTube</h2>
<?php if(!$channels): ?><p class="muted">Nessun canale collegato.</p><?php endif; ?>
<?php foreach($channels as $c): $inv=ytInventoryStored($c); ?><article class="schedule-event"><div class="section-head"><div><h3><?= e($c['title']) ?></h3><p><?= e($c['id']) ?> · <?= $c['synced_at']?e('Sync '.localDate($c['synced_at'])):'Inventario non sincronizzato' ?></p></div>
<?php if(canManageRegies($user)): ?><form method="post" class="schedule-actions"><?= csrfField() ?><input type="hidden" name="channel" value="<?= e($c['id']) ?>"><button name="action" value="sync" class="secondary">Sincronizza chiavi e playlist</button><button name="action" value="poll" class="secondary">Dirette attive / future</button></form><?php endif; ?></div>
<?php foreach($inv['streams'] as $st): ?><p class="muted"><?= e($st['title']) ?> · <?= e($st['state']) ?> · salute <?= e($st['health']?:'—') ?></p><?php endforeach; ?>
<?php if($remoteChannel===$c['id']): ?><?php if(!$remote): ?><p>Nessuna diretta attiva o futura rilevata.</p><?php endif; ?><?php foreach($remote as $r): ?><p><a href="https://www.youtube.com/watch?v=<?= e($r['id']) ?>" target="_blank" rel="noopener noreferrer"><?= e($r['title']) ?></a> · <?= e($r['state']) ?> · <?= e($r['start']) ?></p><?php endforeach; ?><?php endif; ?>
</article><?php endforeach; ?></section>
<?php if(canManageRegies($user)&&$channels&&$agents): ?>
<section class="panel setup-next"><h2>Nuovo modello diretta</h2>
<form method="get" class="schedule-filters"><label>Canale<select name="channel"><?php foreach($channels as $c): ?><option value="<?= e($c['id']) ?>" <?= $c['id']===$channel?'selected':'' ?>><?= e($c['title']) ?></option><?php endforeach; ?></select></label>
<label>Regia<select name="agent"><?php foreach($agents as $a): ?><option value="<?= e($a['id']) ?>" <?= $a['id']===$agent?'selected':'' ?>><?= e($a['label']) ?></option><?php endforeach; ?></select></label><button class="secondary">Carica cataloghi</button></form>
<?php if(empty($inventory['streams'])||empty($catalog['profiles']['names'])): ?><p class="notice">Sincronizza le chiavi riutilizzabili del canale e apri OBS per rilevare i profili della regia.</p><?php else: ?>
<form method="post" enctype="multipart/form-data" class="schedule-form"><?= csrfField() ?><input type="hidden" name="action" value="template"><input type="hidden" name="channel" value="<?= e($channel) ?>"><input type="hidden" name="agent" value="<?= e($agent) ?>">
<label>Nome modello<input name="label" maxlength="100" required placeholder="Messa feriale"></label><label>Titolo predefinito<input name="default_title" maxlength="100" required></label>
<label>Chiave streaming (nome su YouTube)<select name="stream" required><option value="">Scegli</option><?php foreach($inventory['streams'] as $st): ?><option value="<?= e($st['id']) ?>"><?= e($st['title']) ?></option><?php endforeach; ?></select></label>
<label>Profilo OBS<select name="profile" required><option value="">Scegli</option><?php foreach($catalog['profiles']['names'] as $v): ?><option><?= e($v) ?></option><?php endforeach; ?></select></label>
<label class="schedule-wide">Descrizione<textarea name="description" rows="5" maxlength="5000"></textarea></label>
<label>Visibilità<select name="privacy"><option value="private">Privata (test)</option><option value="unlisted">Non in elenco</option><option value="public">Pubblica</option></select></label>
<label>Destinata ai bambini?<select name="kids" required><option value="">Seleziona</option><option value="0">No</option><option value="1">Sì</option></select></label>
<label>Playlist<select name="playlist"><option value="">Nessuna</option><?php foreach($inventory['playlists'] as $p): ?><option value="<?= e($p['id']) ?>"><?= e($p['title']) ?></option><?php endforeach; ?></select></label>
<label>Miniatura (JPG / PNG, max 2 MiB)<input type="file" name="thumbnail" accept="image/jpeg,image/png"></label>
<label class="schedule-check"><input type="checkbox" name="dvr" value="1" checked> DVR</label><label class="schedule-check"><input type="checkbox" name="replay" value="1"> Replay non in elenco al termine</label>
<label class="schedule-wide schedule-check"><input type="checkbox" name="confirm_mapping" value="1" required> Confermo che il profilo OBS usa esattamente questa chiave, verificata in YouTube Studio.</label>
<p class="hint schedule-wide">Auto start e auto stop sono obbligatori per l’automazione. Il modello è una configurazione immutabile: per cambiare miniatura, playlist o impostazioni crea un nuovo modello.</p><button>Crea modello</button></form>
<?php endif; ?></section><?php endif; ?>
<section class="panel setup-next"><h2>Modelli salvati</h2><?php if(!$templates): ?><p class="muted">Nessun modello.</p><?php endif; ?>
<?php foreach($templates as $t): ?><article class="schedule-event"><div class="section-head"><div><h3><?= e($t['label']) ?><?= $t['archived']?' (archiviato)':'' ?></h3><p><?= e($t['channel_title'].' · '.$t['agent_label'].' · '.$t['profile_name'].' · '.$t['privacy']) ?></p><p><?= e($t['default_title']) ?></p><?php if($t['thumb_mime']): ?><img class="yt-thumb" src="youtube_thumbnail.php?id=<?= e($t['id']) ?>" alt="Miniatura del modello" loading="lazy"><?php endif; ?></div>
<?php if(!$t['archived']&&canManageRegies($user)): ?><form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($t['id']) ?>"><button name="action" value="archive" class="secondary" data-confirm="Archiviare il modello per i nuovi eventi?">Archivia</button></form><?php endif; ?></div></article><?php endforeach; ?></section>
<section class="panel setup-next"><div class="section-head"><div><h2>Sincronizzazione automatica</h2><p><?= $s&&$s['last_run']?e('Ultimo passaggio: '.localDate($s['last_run'])):'Nessuna esecuzione registrata' ?></p></div>
<?php if(canManageRegies($user)): ?><form method="post" class="schedule-actions"><?= csrfField() ?><button name="action" value="run">Esegui ora (1 evento)</button><button name="action" value="replay" class="secondary">Verifica replay</button></form><?php endif; ?></div>
<p class="hint">Il worker crea una diretta per passaggio: eventi singoli disponibili subito (anche molto lontani), ricorrenze entro 14 giorni dalla preparazione OBS. La chiave viene associata nell’ora precedente la preparazione, solo se libera. Programma il cron ogni 1–10 minuti. Errori e operazioni incerte richiedono verifica; nessuna duplicazione automatica dopo un esito ambiguo.</p>
<?php if(isAdmin($user)&&$s): ?><form method="post"><?= csrfField() ?><button class="secondary" name="action" value="cron_key" data-confirm="Generare una nuova chiave cron? La precedente verrà invalidata.">Genera chiave cron HTTPS</button></form>
<?php if($cronKey!==''): ?><pre class="secret"><?= e($cronKey) ?></pre><p>Invia POST a <code><?= e(rtrim($cfg['base_url'],'/').'/youtube_worker.php') ?></code> con header <code>X-StreamControl-Cron</code>. Non usare parametri URL.</p><?php endif; ?><?php endif; ?></section>
<section class="panel setup-next"><h2>Coda e dirette gestite</h2><?php if(!$jobs): ?><p class="muted">Nessun evento YouTube nel palinsesto.</p><?php endif; ?>
<?php foreach($jobs as $j): ?><article class="schedule-event"><div class="section-head"><div><h3><?= e($j['title']) ?></h3><p><?= e(scheduleDate((int)$j['start_at']).' · '.$j['template_label']) ?></p></div><span class="badge <?= $j['status']==='ready'?'online':($j['status']==='error'||$j['status']==='uncertain'?'offline':'stale') ?>"><?= e(YT_LABELS[$j['status']]??$j['status']) ?></span></div>
<?php if($j['remote_status']): ?><p>Stato YouTube: <?= e($j['remote_status']) ?> · <?= e(localDate($j['remote_checked_at'])) ?></p><?php endif; ?><p><?= e($j['message']) ?><?php if($j['broadcast_id']): ?> <a href="https://www.youtube.com/watch?v=<?= e($j['broadcast_id']) ?>" target="_blank" rel="noopener noreferrer">Apri su YouTube</a><?php endif; ?></p>
<?php if(!$j['canceled']&&$j['series_id']===null&&$j['status']==='queued'&&canManageRegies($user)): ?><form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($j['event_id']) ?>"><button name="action" value="create_link">Crea / aggiorna link ora</button></form><?php endif; ?>
<?php if(!$j['canceled']&&$j['broadcast_id']&&in_array($j['status'],['staged','ready'],true)): ?><div class="yt-share"><label>Link YouTube <span class="muted">(<?= e(['private'=>'privata, accesso limitato','unlisted'=>'non in elenco','public'=>'pubblica'][$j['privacy']]??$j['privacy']) ?>)</span><input readonly value="<?= e('https://www.youtube.com/watch?v='.$j['broadcast_id']) ?>"></label><button class="secondary" type="button" data-copy-link="<?= e('https://www.youtube.com/watch?v='.$j['broadcast_id']) ?>">Copia link</button></div><?php endif; ?>
<?php if($j['status']==='error'&&canManageRegies($user)): ?><form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($j['event_id']) ?>"><button class="secondary" name="action" value="retry">Riprova sincronizzazione</button></form><?php endif; ?>
<?php if($j['status']==='uncertain'&&isAdmin($user)): ?><p>Controlla YouTube Studio. Se la diretta esiste, inserisci l’ID video; altrimenti autorizza una nuova creazione.</p>
<form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($j['event_id']) ?>"><label>ID video<input name="video" required maxlength="64"></label><button name="action" value="reconcile" class="secondary">Associa diretta ritrovata</button></form>
<form method="post"><?= csrfField() ?><input type="hidden" name="id" value="<?= e($j['event_id']) ?>"><label class="schedule-check"><input type="checkbox" name="verified_absent" value="1" required> Ho verificato che non esiste alcuna diretta corrispondente</label><button name="action" value="reset_uncertain" class="danger">Autorizza nuova creazione</button></form><?php endif; ?></article><?php endforeach; ?></section>
<?php pageEnd(); ?>
