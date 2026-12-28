<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();$user=requireUser();
if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
$tabs=['regie'=>'Associa regia','youtube'=>'Associa YouTube','cron'=>'Cron','guida'=>'Guida Google Cloud'];
if(isAdmin($user))$tabs['notifiche']='Notifiche';
$tab=$_GET['tab']??'regie';
if(!is_string($tab)||!isset($tabs[$tab]))$tab='regie';
if($tab==='notifiche'&&$_SERVER['REQUEST_METHOD']==='GET')redirect('alerts_setup.php');
$error='';$notice='';$cronKey='';
if($tab==='youtube'){
    $error=(string)($_SESSION['yt_error']??'');$notice=(string)($_SESSION['yt_notice']??'');
    unset($_SESSION['yt_error'],$_SESSION['yt_notice']);
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');
    if(!in_array($action,['settings','connect','sync','cron_key'],true)){http_response_code(400);exit('Operazione non valida.');}
    $tab=$action==='cron_key'?'cron':'youtube';
    if($action!=='sync'&&!isAdmin($user)){http_response_code(403);exit('Accesso amministratore richiesto.');}
    ensureYoutubeSchema();
    try{
        $db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!canManageRegies($actor)||($action!=='sync'&&!isAdmin($actor)))throw new DomainException('Operazione non autorizzata.');
        $db->commit();
        ytLock();
        try{
            $s=ytSettings();
            if($action==='connect'){
                if(!$s)throw new DomainException('Salva prima il client OAuth.');
                $state=randomToken();$verifier=randomToken(32);
                $_SESSION['yt_oauth']=['state'=>$state,'verifier'=>$verifier,'uid'=>(string)$user['id'],'until'=>time()+600,'client'=>$s['client_id']];
                $oauthUrl=ytOAuthUrl($s,$state,$verifier);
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
            }elseif($action==='sync'){
                $channel=field('channel');
                if(!ytId($channel,64))throw new DomainException('Canale non valido.');
                $inv=ytInventory($channel);
                $notice=count($inv['streams']).' chiavi riutilizzabili, '.count($inv['playlists']).' playlist sincronizzate.';
            }
        }finally{ytUnlock();}
        if(isset($oauthUrl))redirect($oauthUrl);
        // Keep a newly generated cron key on this response only, never in the URL or session.
        if($cronKey===''){
            $_SESSION['yt_notice']=$notice;redirect('system_setup.php?tab=youtube');
        }
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=ytMessage($e);if(!($e instanceof DomainException||$e instanceof YtHttpError))error_log('StreamControl Setup: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
if($tab==='regie'){
    $pairCode=(string)($_SESSION['pair_code']??'');unset($_SESSION['pair_code']);
    $error=(string)($_SESSION['pair_error']??'');unset($_SESSION['pair_error']);
    $notice=(string)($_SESSION['flash']??'');unset($_SESSION['flash']);
    $pairings=q('SELECT id,label,expires_at FROM sc_pairings WHERE expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL AND canceled_at IS NULL ORDER BY id DESC LIMIT 100')->fetchAll();
    $regies=q('SELECT label,hostname,last_seen FROM sc_agents WHERE revoked_at IS NULL ORDER BY label')->fetchAll();
}else{
    // Do not touch the association form/schema on its own tab.
    ensureYoutubeSchema();$s=ytSettings();
    if($tab==='youtube')$channels=q('SELECT id,title,inventory,synced_at FROM sc_yt_channels ORDER BY title')->fetchAll();
}
pageStart('Setup sistema',true);
?>
<div class="heading"><div><h1>Setup sistema</h1><p>Postazioni, collegamenti YouTube e configurazione delle automazioni.</p></div></div>
<nav class="setup-tabs" aria-label="Configurazione del sistema"><?php foreach($tabs as $k=>$label): ?><a href="system_setup.php?tab=<?= e($k) ?>"<?= $k===$tab?' aria-current="page"':'' ?>><?= e($label) ?></a><?php endforeach; ?></nav>
<?php notice($error);notice($notice,'success'); ?>
<?php if($tab==='regie'): ?>
<?php if($pairCode!==''): ?><section class="panel pairing-result"><h2>Codice di associazione</h2><p>Valido per 10 minuti, utilizzabile una sola volta. Copialo nell’agent Windows; non sarà mostrato nuovamente dopo l’aggiornamento della pagina.</p>
<pre class="secret"><?= e($pairCode) ?></pre><p class="muted">Server: <strong><?= e(rtrim($cfg['base_url'],'/')) ?></strong></p></section><?php endif; ?>
<div class="setup-columns">
<section class="panel"><h2>Nuova postazione</h2><p>Genera un codice monouso e inseriscilo nella scheda Setup dell’agent.</p>
<form method="post" action="index.php" class="setup-form"><?= csrfField() ?><input type="hidden" name="action" value="pair"><label>Nome postazione<input name="label" placeholder="Regia principale" maxlength="100" required></label><div class="setup-actions"><button>Genera codice</button></div></form>
<?php if($pairings): ?><div class="section-head pending"><h3>Codici in attesa</h3></div><?php foreach($pairings as $p): ?><div class="pending-row"><div><strong><?= e($p['label']) ?></strong><small>Scade <?= e(localDate($p['expires_at'])) ?></small></div><form method="post" action="index.php"><?= csrfField() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="ghost">Annulla</button></form></div><?php endforeach; ?><?php endif; ?></section>
<section class="panel"><div class="section-head"><h2>Postazioni associate</h2><a href="index.php">Vai alle regie</a></div>
<?php if(!$regies): ?><p class="muted">Nessuna postazione associata.</p><?php endif; ?>
<div class="setup-card-list"><?php foreach($regies as $r): ?><div class="setup-mini-card"><strong><?= e($r['label']) ?></strong><small><?= e($r['hostname']??'') ?> · <?= $r['last_seen']?e(localDate($r['last_seen'])):'In attesa del primo contatto' ?></small></div><?php endforeach; ?></div></section>
</div>
<?php elseif($tab==='youtube'): ?>
<?php if(!extension_loaded('curl'))notice('PHP cURL non disponibile: abilitalo prima di collegare Google.'); ?>
<?php if(isAdmin($user)): ?>
<section class="panel"><div class="section-head setup-section-head"><div><h2>Collegamento Google Cloud</h2><p>Credenziali OAuth per tutti i canali YouTube collegati.</p></div><span class="badge <?= $s?'online':'offline' ?>"><?= $s?'Configurato':'Da configurare' ?></span></div>
<p class="hint">Redirect URI da autorizzare in Google Cloud:</p>
<div class="yt-share setup-copy"><label>URI di reindirizzamento<input readonly value="<?= e(ytRedirectUri()) ?>"></label><button class="secondary" type="button" data-copy-link="<?= e(ytRedirectUri()) ?>">Copia URI</button></div>
<p><a href="system_setup.php?tab=guida">Come configurare Google Cloud e OAuth</a></p>
<form method="post" action="system_setup.php?tab=youtube" class="schedule-form setup-form"><?= csrfField() ?><input type="hidden" name="action" value="settings">
<label>Client ID<input name="client_id" required maxlength="255" value="<?= e($s['client_id']??'') ?>"></label>
<label>Client secret<input name="client_secret" type="password" maxlength="255" autocomplete="new-password" <?= !$s?'required':'' ?> placeholder="<?= $s?'Lascia vuoto per mantenere il secret':'' ?>"></label>
<div class="schedule-wide setup-actions"><button>Salva credenziali</button></div></form>
<div class="setup-divider"><h3>Autorizza canali</h3><p>Collega un canale per volta utilizzando l’account Google che può accedere alle sue API.</p>
<?php if($s): ?><form method="post" action="system_setup.php?tab=youtube" class="setup-actions"><?= csrfField() ?><button name="action" value="connect">Collega / riautorizza un canale</button></form><?php else: ?><p class="muted">Salva le credenziali OAuth per abilitare il collegamento dei canali.</p><?php endif; ?></div></section>
<?php else: ?><section class="panel"><h2>Collegamento Google Cloud</h2><p>La modifica delle credenziali e l’autorizzazione dei canali sono riservate agli amministratori.</p><a href="system_setup.php?tab=guida">Guida Google Cloud</a></section><?php endif; ?>
<section class="panel setup-next"><div class="section-head setup-section-head"><h2>Canali collegati</h2><a href="youtube.php">Vai a YouTube Live Manager</a></div>
<?php if(!$channels): ?><p class="muted">Nessun canale collegato.</p><?php endif; ?>
<div class="setup-card-list"><?php foreach($channels as $c): $inv=ytInventoryStored($c); ?><article class="setup-mini-card yt-channel"><div class="yt-channel-info"><h3><?= e($c['title']) ?></h3><p><?= e($c['id']) ?></p><small><?= $c['synced_at']?e('Ultimo sync '.localDate($c['synced_at'])):'Inventario non sincronizzato' ?> · <?= count($inv['streams']) ?> chiavi · <?= count($inv['playlists']) ?> playlist</small></div>
<form method="post" action="system_setup.php?tab=youtube" class="setup-actions"><?= csrfField() ?><input type="hidden" name="channel" value="<?= e($c['id']) ?>"><button name="action" value="sync" class="secondary">Sincronizza chiavi e playlist</button></form></article><?php endforeach; ?></div></section>
<?php elseif($tab==='cron'): ?>
<section class="panel"><div class="section-head setup-section-head"><h2>Sincronizzazione automatica</h2><span class="badge <?= $s&&$s['last_run']?'online':'waiting' ?>"><?= $s&&$s['last_run']?'Ultimo passaggio registrato':'In attesa' ?></span></div>
<p><?= $s&&$s['last_run']?e('Ultimo passaggio: '.localDate($s['last_run'])):'Nessuna esecuzione registrata' ?></p>
<h3>Processo PHP su hosting</h3><p>Configura il processo cron per eseguire il file <code>public/youtube_worker.php</code> dal percorso reale di StreamControl. Scegli un intervallo disponibile sul tuo piano di hosting (ad esempio 30 minuti se questo è il minimo offerto dal pannello Aruba). Imposta lo stesso intervallo atteso in Configura notifiche. Per passaggi più frequenti usa il cron HTTPS esterno. Dalla 0.8.0 lo stesso processo controlla anche gli allarmi. <a href="alerts.php">Centro allarmi</a>.</p>
<pre class="secret">php /percorso/SC/public/youtube_worker.php</pre><p class="hint">Adatta il percorso assoluto e il comando al pannello hosting. Il cron PHP locale non richiede una chiave HTTPS. <a href="https://guide.aruba.it/hosting-e-domini/hosting/hosting-linux/pannello-controllo-linux/processi-cron" target="_blank" rel="noopener noreferrer">Guida Aruba</a>.</p>
<div class="setup-divider"><h3>Alternativa: cron HTTPS esterno</h3><p>Invia una richiesta POST all’endpoint con l’header <code>X-StreamControl-Cron</code>. Non inserire la chiave nell’URL.</p><pre class="secret"><?= e(rtrim($cfg['base_url'],'/').'/youtube_worker.php') ?></pre>
<?php if(isAdmin($user)&&$s): ?><form method="post" action="system_setup.php?tab=cron" class="setup-actions"><?= csrfField() ?><button class="secondary" name="action" value="cron_key" data-confirm="Generare una nuova chiave cron? La precedente verrà invalidata.">Genera chiave cron HTTPS</button></form>
<?php elseif(!isAdmin($user)): ?><p class="muted">La generazione della chiave è riservata agli amministratori.</p><?php else: ?><p class="muted">Configura prima OAuth nella scheda Associa YouTube.</p><?php endif; ?>
<?php if($cronKey!==''): ?><pre class="secret"><?= e($cronKey) ?></pre><p>Conserva la chiave in modo sicuro: non verrà mostrata di nuovo.</p><?php endif; ?></div></section>
<?php else: ?>
<?php require dirname(__DIR__).'/private/google_cloud_guide.php'; ?>
<?php endif; ?>
<?php pageEnd(); ?>
