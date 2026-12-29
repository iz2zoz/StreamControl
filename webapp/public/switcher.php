<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/view.php';
require dirname(__DIR__).'/private/schedule.php';
requireAccountsSchema();sessionInit();$user=requireUser();ensureScheduleSchema();
$agents=q('SELECT id,label,hostname FROM sc_agents WHERE revoked_at IS NULL ORDER BY label,id')->fetchAll();
$id=$_GET['agent']??($agents[0]['id']??'');
if(!is_string($id)||($id!==''&&!in_array($id,array_column($agents,'id'),true))){
    http_response_code(404);exit('Regia non trovata.');
}
$selected=null;foreach($agents as $a)if($a['id']===$id)$selected=$a;
$controlEvent=null;
if($selected){
    $ov=overrideDecode(overrideState($id)['current_json']??null);
    if($ov)$controlEvent=$ov['event_id'];
    else $controlEvent=q('SELECT id FROM sc_schedule_events WHERE agent_id=? AND canceled=0 AND prepare_at<=? AND close_at>=? ORDER BY prepare_at LIMIT 1',[$id,time()+7200,time()])->fetchColumn();
}
pageStart('Regia live',true);
?>
<div class="heading"><div><h1>Regia live</h1><p>Controllo encoder, scene, sorgenti e audio OBS</p></div><div class="page-actions"><?php if($selected): ?><a class="button secondary" href="obs.php?agent=<?= e($id) ?>">Stato OBS</a><?php endif; ?><a class="button secondary" href="multiview.php">Multiview</a></div></div>
<?php if(!$selected): ?><section class="panel"><h2>Nessuna regia associata</h2><p>Associa una postazione per utilizzare la regia live.</p><?php if(canManageRegies($user)): ?><a class="button" href="system_setup.php?tab=regie">Associa regia</a><?php endif; ?></section><?php else: ?>
<section class="panel switch-toolbar"><form method="get" class="switch-select-regie"><label>Regia<select name="agent"><?php foreach($agents as $a): ?><option value="<?= e($a['id']) ?>" <?= $a['id']===$id?'selected':'' ?>><?= e($a['label'].' · '.$a['hostname']) ?></option><?php endforeach; ?></select></label><button class="secondary">Apri regia</button></form>
<div><span id="sw-obs-status" class="badge stale">In attesa</span><p id="sw-updated" class="muted switch-meta">—</p></div></section>
<div id="switcher" data-agent="<?= e($id) ?>" data-label="<?= e($selected['label']) ?>" data-csrf="<?= e($_SESSION['csrf']) ?>" data-operator="<?= canManageRegies($user)?'1':'0' ?>">
<section class="panel setup-next">
<div class="section-head switch-head"><div><h2><?= e($selected['label']) ?></h2><p id="sw-collection" class="switch-meta">Raccolta scene: —</p></div><span class="badge stale" id="sw-mode">Studio Mode —</span></div>
<div class="mv-screens switch-screens">
<?php foreach(['preview'=>'Preview','program'=>'Program'] as $kind=>$label): ?>
<div class="mv-screen <?= e($kind) ?>"><div class="mv-screen-title"><?= e($label) ?></div><div class="mv-image"><img id="sw-<?= e($kind) ?>-image" alt="<?= e($label) ?>" hidden><div id="sw-<?= e($kind) ?>-placeholder" class="mv-placeholder">In attesa di miniature</div></div><div id="sw-<?= e($kind) ?>-name" class="mv-scene switch-scene-name">—</div></div>
<?php endforeach; ?>
</div>
<p class="muted switch-meta" id="sw-frames">Miniature non disponibili</p>
</section>
<section class="panel setup-next">
 <div class="section-head switch-head"><h2>Streaming e registrazione</h2><?php if($controlEvent): ?><a class="button secondary" href="override.php?event=<?= e($controlEvent) ?>"><?= !empty($ov)?'Override attivo':'Override evento' ?></a><?php else: ?><a class="button secondary" href="palinsesto.php?regia=<?= e($id) ?>">Palinsesto</a><?php endif; ?></div>
 <div class="switch-output-grid">
  <div><h3>Streaming <span id="sw-stream-state" class="badge stale">—</span></h3>
   <div class="switch-output-actions"><button type="button" id="sw-start-stream" disabled>Avvia streaming</button><button type="button" id="sw-stop-stream" class="danger" disabled>Termina streaming</button></div></div>
  <div><h3>Registrazione <span id="sw-record-state" class="badge stale">—</span></h3>
   <div class="switch-output-actions"><button type="button" id="sw-start-record" disabled>Avvia registrazione</button><button type="button" id="sw-stop-record" class="danger" disabled>Termina registrazione</button></div></div>
 </div>
 <p class="hint" id="sw-output-reason">Attendi lo stato dell’encoder.</p>
</section>
<section class="panel setup-next switch-control">
 <div class="section-head switch-head"><h2>Scene e transizioni</h2><span id="sw-control-status" class="badge stale">In attesa</span></div>
 <p id="sw-reason" role="status">Attendi il catalogo della regia.</p>
 <div id="sw-scene-buttons" class="switch-scene-grid" aria-label="Scene OBS"></div>
 <div class="switch-actions">
  <label>Transizione corrente<select id="sw-transition-select" disabled><option>Non disponibile</option></select></label>
  <button type="button" id="sw-transition-apply" class="secondary" disabled>Applica transizione</button>
  <button type="button" id="sw-take" class="switch-take" disabled>TAKE · Transizione</button>
 </div>
 <p class="hint" id="sw-mode-hint">Con Studio Mode attiva, seleziona la Preview e poi premi TAKE. Senza Studio Mode, la scelta della scena la manda direttamente in Program.</p>
 <p class="hint">La transizione selezionata resta attiva in OBS. Advanced Scene Switcher continua a funzionare e può sovrascrivere una scelta manuale. I comandi di scena non alterano la programmazione né gli output.</p>
</section>
<section class="panel setup-next">
 <div class="section-head switch-head"><h2>Sorgenti nelle scene correnti</h2><span id="sw-source-status" class="badge stale">In attesa</span></div>
 <p class="hint" id="sw-source-reason">Attendi l’elenco delle sorgenti.</p>
 <div id="sw-source-list" class="switch-source-grid" aria-label="Sorgenti Program e Preview"></div>
 <p class="hint">Mostra/nascondi modifica la visibilità dell’elemento nella scena indicata, come l’occhio in OBS. Non è un mute audio. Una modifica a Program o a una scena riutilizzata può avere effetto in onda; Advanced Scene Switcher può modificarla nuovamente.</p>
</section>
<section class="panel setup-next">
 <div class="section-head switch-head"><h2>Mixer audio OBS</h2><span id="sw-audio-status" class="badge stale">In attesa</span></div>
 <p class="hint" id="sw-audio-reason">Attendi il catalogo audio della regia.</p>
 <div id="sw-audio-list" class="switch-audio-list" aria-label="Mixer audio"></div>
 <p class="hint">Picco del segnale campionato (dBFS), non monitoraggio in tempo reale. Il fader indica il volume configurato in OBS. Mute e volume agiscono sulla sorgente in tutte le scene che la utilizzano; non sulla singola istanza. Advanced Scene Switcher può modificare nuovamente lo stato.</p>
</section>
<section class="panel setup-next">
 <div class="section-head switch-head"><h2>Esito comandi</h2><button type="button" id="sw-cancel" class="ghost" hidden disabled>Annulla prima dell'invio</button></div>
 <p id="sw-request" role="status">Nessun comando richiesto da questa pagina.</p>
 <div class="switch-last"><strong id="sw-last-action">—</strong><span id="sw-last-status" class="muted">Nessun comando registrato</span><small id="sw-last-result"></small></div>
 <p class="hint">I comandi scadono dopo 15 secondi se non consegnati. In caso di esito incerto verifica Program/Preview prima di intervenire nuovamente.</p>
</section>
</div>
<noscript><p>Abilita JavaScript per utilizzare la regia live.</p></noscript>
<script src="assets/switcher.js?v=0.11.0" defer></script>
<?php endif; pageEnd(); ?>
