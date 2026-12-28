<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/view.php';
require dirname(__DIR__).'/private/alerts.php';
requireAccountsSchema();sessionInit();$user=requireUser();
if(!isAdmin($user)){http_response_code(403);exit('Accesso amministratore richiesto.');}
ensureAlertsSchema();
$error='';$notice=(string)($_SESSION['alerts_setup_notice']??'');unset($_SESSION['alerts_setup_notice']);
$agents=q('SELECT id,label FROM sc_agents WHERE revoked_at IS NULL ORDER BY label,id')->fetchAll();
$byId=array_column($agents,null,'id');
$scope=$_GET['regia']??'';if(!is_string($scope)||($scope!==''&&!isset($byId[$scope])))$scope='';
if($_SERVER['REQUEST_METHOD']==='POST'){
    csrf();$action=field('action');$locked=false;
    try{
        alLock();$locked=true;$db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!isAdmin($actor))throw new DomainException('Accesso amministratore richiesto.');
        $s=alSettings();
        if($action==='settings'){
            $minutes=scheduleInt(field('cron_minutes'),1,60,'Intervallo cron');
            $telegram=field('telegram_enabled')==='1';$email=field('email_enabled')==='1';
            $chat=trim(field('telegram_chat'));$token=trim(field('telegram_token'));
            $clear=field('clear_token')==='1';
            $from=trim(field('email_from'));$to=trim(field('email_to'));
            if(($chat!==''&&!alValidChat($chat))||($token!==''&&!alValidToken($token))||($clear&&$token!==''))throw new DomainException('Token o chat ID Telegram non validi.');
            if(($from!==''&&!alValidAddress($from))||($to!==''&&!alValidAddress($to)))throw new DomainException('Inserisci singoli indirizzi e-mail validi.');
            $secret=$clear?null:($token!==''?seal($token,alKeySecret()):$s['telegram_secret']);
            if($telegram&&(!$secret||!alValidChat($chat)))throw new DomainException('Per abilitare Telegram inserisci token e chat ID.');
            if($email&&(!alValidAddress($from)||!alValidAddress($to)))throw new DomainException('Per abilitare e-mail indica mittente e destinatario.');
            $changed=$secret!==$s['telegram_secret']||$chat!==$s['telegram_chat']||$from!==$s['email_from']||$to!==$s['email_to']||
                (int)$telegram!==(int)$s['telegram_enabled']||(int)$email!==(int)$s['email_enabled'];
            q('UPDATE sc_alert_settings SET cron_minutes=?,telegram_enabled=?,telegram_secret=?,telegram_chat=?,email_enabled=?,email_from=?,email_to=?,config_version=config_version+? WHERE id=1',
                [$minutes,(int)$telegram,$secret,$chat,(int)$email,$from,$to,(int)$changed]);
            if($changed)q("UPDATE sc_alert_outbox SET status='skipped',updated_at=? WHERE status='queued'",[time()]);
            audit('user:'.$actor['id'],'alerts.settings');$notice='Destinazioni salvate. Le nuove notifiche usano la configurazione corrente.';
        }elseif($action==='rules'||$action==='reset_rules'){
            $scope=field('scope');
            if($scope!==''&&(!scheduleId($scope)||!q('SELECT id FROM sc_agents WHERE id=? AND revoked_at IS NULL FOR UPDATE',[$scope])->fetchColumn()))throw new DomainException('Regia non valida.');
            if($action==='reset_rules'){
                if($scope==='')throw new DomainException('Seleziona una regia.');
                q('DELETE FROM sc_alert_rules WHERE scope=?',[$scope]);$notice='Regole predefinite ripristinate.';
            }else{
                $kinds=array_keys(ALERT_KINDS);if($scope!=='')$kinds=array_values(array_diff($kinds,['cron_late']));
                $values=[];
                foreach(['monitor','telegram','email'] as $name){
                    $v=$_POST[$name]??[];
                    if(!is_array($v)||!array_is_list($v)||count($v)>count($kinds))throw new DomainException('Regole non valide.');
                    foreach($v as $kind)if(!is_string($kind)||!in_array($kind,$kinds,true))throw new DomainException('Regole non valide.');
                    $values[$name]=$v;
                }
                foreach($kinds as $kind){
                    $monitor=in_array($kind,$values['monitor'],true);
                    q('INSERT INTO sc_alert_rules(scope,kind,monitor,telegram,email) VALUES(?,?,?,?,?) ON DUPLICATE KEY UPDATE monitor=VALUES(monitor),telegram=VALUES(telegram),email=VALUES(email)',
                        [$scope,$kind,(int)$monitor,(int)($monitor&&in_array($kind,$values['telegram'],true)),(int)($monitor&&in_array($kind,$values['email'],true))]);
                }
                $notice='Regole salvate; saranno applicate al prossimo controllo.';
            }
            audit('user:'.$actor['id'],'alerts.rules',$scope);
        }elseif($action==='test'){
            $channel=field('channel');if(!in_array($channel,['telegram','email'],true)||!alChannelEnabled($s,$channel))throw new DomainException('Abilita e salva prima questa destinazione.');
            if(!rate('alerts-test:'.$channel,3))throw new DomainException('Troppi test; attendi qualche minuto.');
            audit('user:'.$actor['id'],'alerts.test',$channel);$db->commit();
            $sent=alDeliver($s,$channel,'StreamControl · Messaggio di test. Conferma la ricezione su questo canale.');
            if($sent==='sent')$notice='Messaggio accettato dal servizio; controlla la ricezione.';
            else $error='Invio di prova non confermato ('.$sent.'). Controlla configurazione, connettività e log del provider.';
        }else throw new DomainException('Operazione non valida.');
        if($db->inTransaction())$db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof DomainException?$e->getMessage():'Errore interno. Verificare il log PHP.';if(!($e instanceof DomainException))error_log('StreamControl alerts setup: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
    finally{if($locked)alUnlock();}
    if($error===''){$_SESSION['alerts_setup_notice']=$notice;redirect('alerts_setup.php'.($scope!==''?'?regia='.$scope:''));}
}elseif($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
$s=alSettings();$rules=alRules();
pageStart('Notifiche',true);
?>
<div class="heading"><div><h1>Setup sistema</h1><p>Monitoraggio e destinazioni degli allarmi.</p></div><a class="button secondary" href="alerts.php">Centro allarmi</a></div>
<nav class="setup-tabs" aria-label="Configurazione del sistema"><a href="system_setup.php?tab=regie">Associa regia</a><a href="system_setup.php?tab=youtube">Associa YouTube</a><a href="system_setup.php?tab=cron">Cron</a><a href="system_setup.php?tab=guida">Guida Google Cloud</a><a href="alerts_setup.php" aria-current="page">Notifiche</a></nav>
<?php notice($error);notice($notice,'success'); ?>
<section class="panel"><h2>Destinazioni e intervallo</h2>
<p>Entrambi i canali sono disattivati all'installazione. Dopo averli configurati, abilita le notifiche nelle regole sottostanti.</p>
<form method="post" class="setup-form schedule-form"><?= csrfField() ?><input type="hidden" name="action" value="settings">
<label>Intervallo del cron atteso (minuti)<input name="cron_minutes" type="number" min="1" max="60" required value="<?= e($s['cron_minutes']) ?>"></label>
<p class="hint">Imposta la stessa frequenza del processo PHP sul server. L'intervallo non cambia automaticamente il cron Aruba; il ritardo è segnalato dopo ulteriori 2 minuti.</p>
<div class="schedule-wide alerts-config-grid">
<div class="setup-mini-card"><h3>Telegram</h3><label class="schedule-check"><input type="checkbox" name="telegram_enabled" value="1" <?= $s['telegram_enabled']?'checked':'' ?>> Abilita invio Telegram</label>
<label>Token del bot<input type="password" name="telegram_token" maxlength="125" autocomplete="new-password" placeholder="<?= $s['telegram_secret']?'Token salvato · lascia vuoto per mantenerlo':'Token da BotFather' ?>"></label>
<?php if($s['telegram_secret']): ?><label class="schedule-check"><input type="checkbox" name="clear_token" value="1"> Elimina token salvato</label><?php endif; ?>
<label>Chat ID / @canale<input name="telegram_chat" maxlength="80" value="<?= e($s['telegram_chat']) ?>" placeholder="-100…"></label>
<p class="hint">Crea il bot con <a href="https://t.me/BotFather" target="_blank" rel="noopener noreferrer">@BotFather</a>, avvia una conversazione o aggiungilo al gruppo/canale e recupera il chat ID. Il token è cifrato e non viene mostrato.</p></div>
<div class="setup-mini-card"><h3>E-mail</h3><label class="schedule-check"><input type="checkbox" name="email_enabled" value="1" <?= $s['email_enabled']?'checked':'' ?>> Abilita invio e-mail</label>
<label>Mittente<input type="email" name="email_from" maxlength="254" value="<?= e($s['email_from']) ?>" placeholder="streamcontrol@tuodominio.it"></label>
<label>Destinatario<input type="email" name="email_to" maxlength="254" value="<?= e($s['email_to']) ?>"></label>
<p class="hint">Invio tramite PHP mail() dell'hosting; usa un mittente autorizzato del tuo dominio. Non occorrono credenziali SMTP. La ricezione va verificata con un test. <a href="https://guide.aruba.it/hosting-e-domini/hosting/gestione-strumenti-hosting/pubblicazione-gestione-sito/gestione-php-linux-gestiti-hyper" target="_blank" rel="noopener noreferrer">Test PHP mail su Aruba</a>.</p></div>
</div><div class="schedule-wide setup-actions"><button>Salva configurazione</button></div>
</form>
<div class="setup-divider"><h3>Controllo indipendente (opzionale)</h3><p>Il cron esistente controlla gli allarmi a ogni passaggio. Per controlli più frequenti, o per rilevare il cron fermo, un server esterno sempre acceso può chiamare questo endpoint via POST autenticato, ad esempio una volta al minuto. Non modifica il palinsesto e non interroga YouTube.</p><div class="yt-share"><label>URL watchdog<input readonly value="<?= e(rtrim($cfg['base_url'],'/').'/alerts_worker.php') ?>"></label><button class="secondary" type="button" data-copy-link="<?= e(rtrim($cfg['base_url'],'/').'/alerts_worker.php') ?>">Copia URL</button></div><p class="hint">Header <code>X-StreamControl-Cron</code> con la stessa chiave HTTPS generata in <a href="system_setup.php?tab=cron">Setup sistema → Cron</a>. Non includere la chiave nell'URL. Se l'hosting è irraggiungibile serve anche un allarme del monitor esterno.</p></div>
<div class="setup-divider"><h3>Verifica i canali salvati</h3><div class="setup-actions">
<?php foreach(['telegram'=>'Telegram','email'=>'E-mail'] as $ch=>$label): ?><form action="alerts_setup.php" method="post"><?= csrfField() ?><input type="hidden" name="action" value="test"><input type="hidden" name="channel" value="<?= e($ch) ?>"><button class="secondary" <?= !alChannelEnabled($s,$ch)?'disabled':'' ?>>Invia test <?= e($label) ?></button></form><?php endforeach; ?>
</div></div></section>
<section class="panel setup-next"><div class="section-head setup-section-head"><div><h2>Regole di monitoraggio e notifica</h2><p>Le regie ereditano le regole predefinite finché non vengono personalizzate. Il cron è una regola di sistema.</p></div></div>
<form method="get" class="setup-actions alerts-select"><label>Applica a<select name="regia"><option value="">Predefiniti / sistema</option><?php foreach($agents as $a): ?><option value="<?= e($a['id']) ?>" <?= $a['id']===$scope?'selected':'' ?>><?= e($a['label']) ?></option><?php endforeach; ?></select></label><button class="secondary">Carica regole</button></form>
<?php if($scope!==''): ?><p class="hint"><?= isset($rules[$scope])?'Regole personalizzate per questa regia.':'Questa regia usa i predefiniti. Salvando, crei una configurazione personalizzata.' ?> Se il PC viene spento normalmente, disabilita almeno il monitoraggio offline.</p><?php endif; ?>
<form method="post" class="alerts-rules"><?= csrfField() ?><input type="hidden" name="scope" value="<?= e($scope) ?>"><input type="hidden" name="action" value="rules">
<div class="table-wrap"><table><thead><tr><th>Tipo di allarme</th><th>Monitoraggio</th><th>Telegram</th><th>E-mail</th></tr></thead><tbody>
<?php foreach(ALERT_KINDS as $kind=>$info): if($scope!==''&&$kind==='cron_late')continue;$r=alRule($rules,$scope,$kind); ?>
<tr><td><strong><?= e($info[0]) ?></strong><small><?= $info[1]==='critical'?'Critico':'Attenzione' ?></small></td>
<?php foreach(['monitor'=>'Monitoraggio','telegram'=>'Telegram','email'=>'E-mail'] as $col=>$name): ?><td><input class="alert-check" type="checkbox" name="<?= e($col) ?>[]" value="<?= e($kind) ?>" <?= $r[$col]?'checked':'' ?> aria-label="<?= e($info[0].': '.$name) ?>"></td><?php endforeach; ?></tr>
<?php endforeach; ?></tbody></table></div><div class="setup-actions"><button>Salva regole</button></div></form>
<?php if($scope!==''&&isset($rules[$scope])): ?><form class="setup-actions setup-next" method="post"><?= csrfField() ?><input type="hidden" name="scope" value="<?= e($scope) ?>"><button name="action" value="reset_rules" class="secondary" data-confirm="Ripristinare le regole predefinite per questa regia?">Ripristina predefiniti</button></form><?php endif; ?>
<p class="hint">Le notifiche vengono inviate solo se la regola e il relativo canale sono abilitati. I ripristini sono notificati solo dopo una notifica di apertura accettata. Nessun invio periodico per lo stesso incidente.</p></section>
<?php pageEnd(); ?>
