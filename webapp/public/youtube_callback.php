<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
require dirname(__DIR__).'/private/view.php';
// Existing main session uses SameSite=Strict. On the cross-site GET do not
// start a session. The user completes the exchange by a same-origin POST.
if($_SERVER['REQUEST_METHOD']==='GET'){
    $state=$_GET['state']??'';$code=$_GET['code']??'';
    pageStart('Collegamento YouTube');
    if(!is_string($state)||!preg_match('/^[0-9a-f]{64}$/D',$state)||!is_string($code)||strlen($code)>2048||$code===''||isset($_GET['error'])){
        ?><section class="panel"><h1>Collegamento non completato</h1><p>Torna a StreamControl e riprova.</p><a class="button" href="system_setup.php?tab=youtube">Torna ad Associa YouTube</a></section><?php
    }else{
        ?><section class="panel"><h1>Conferma collegamento YouTube</h1><p>Completa la procedura nella stessa sessione amministratore di StreamControl.</p>
        <form method="post"><input type="hidden" name="state" value="<?= e($state) ?>"><input type="hidden" name="code" value="<?= e($code) ?>"><button>Completa collegamento</button></form></section><?php
    }
    pageEnd();exit;
}
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);exit;}
requireAccountsSchema();sessionInit();$user=requireAdmin();ensureYoutubeSchema();
$pending=$_SESSION['yt_oauth']??null;unset($_SESSION['yt_oauth']);
if(!is_array($pending)||($pending['until']??0)<time()||($pending['uid']??null)!==(string)$user['id']||!hash_equals($pending['state'],field('state'))||field('code')===''||strlen(field('code'))>2048){
    http_response_code(403);exit('Collegamento scaduto o sessione non valida. Riprova da StreamControl.');
}
try{
    ytLock();
    try{
        $s=ytSettings();if(!$s||$s['client_id']!==$pending['client'])throw new DomainException('Configurazione OAuth cambiata.');
        $token=ytToken(['grant_type'=>'authorization_code','code'=>field('code'),'redirect_uri'=>ytRedirectUri(),'code_verifier'=>$pending['verifier']],$s);
        if(!is_string($token['access_token']??null)||preg_match('/[\r\n]/',$token['access_token'])||!is_string($token['refresh_token']??null)||$token['refresh_token']==='')throw new DomainException('Google non ha restituito un refresh token. Riprova con il consenso completo.');
        $channels=ytList($token['access_token'],'channels',['part'=>'id,snippet','mine'=>'true','maxResults'=>50],1);
        if(count($channels)!==1||!ytId($channels[0]['id']??null,64))throw new DomainException('Seleziona un singolo canale YouTube autorizzato.');
        $c=$channels[0];
        $db->beginTransaction();accountLock();$actor=lockActor($user);
        if(!isAdmin($actor))throw new DomainException('Operazione non autorizzata.');
        q('INSERT INTO sc_yt_channels(id,title,refresh_secret) VALUES(?,?,?) ON DUPLICATE KEY UPDATE title=VALUES(title),refresh_secret=VALUES(refresh_secret)',[$c['id'],ytText((string)($c['snippet']['title']??$c['id']),255,'Nome canale'),ytSeal($token['refresh_token'])]);
        audit('user:'.$user['id'],'youtube.connect',$c['id']);$db->commit();
        $_SESSION['yt_notice']='Canale collegato. Sincronizza le chiavi e le playlist.';
    }finally{ytUnlock();}
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$_SESSION['yt_error']=ytMessage($e);}
redirect('system_setup.php?tab=youtube');
