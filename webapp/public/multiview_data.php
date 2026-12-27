<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/multiview.php';
requireAccountsSchema();sessionInit(false);
$user=requireUser();
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);header('Allow: POST');exit;}
csrf();session_write_close();ensureObsSchema();
// Single short lease shared by all authenticated viewers; no persistent demand.
q("INSERT INTO sc_multiview_watch(id,viewed_until) VALUES(1,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 16 SECOND))
   ON DUPLICATE KEY UPDATE viewed_until=VALUES(viewed_until)");
q("UPDATE sc_multiview_frames SET payload=NULL,updated_at=NULL WHERE updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 16 SECOND)");
$rows=q("SELECT a.id,a.label,a.last_seen,a.revoked_at,s.state,s.updated_at AS obs_at,
   f.enabled,f.payload,f.updated_at AS frame_at FROM sc_agents a
   LEFT JOIN sc_obs_status s ON s.agent_id=a.id
   LEFT JOIN sc_multiview_frames f ON f.agent_id=a.id
   WHERE a.revoked_at IS NULL ORDER BY a.label,a.id")->fetchAll();
$out=[];
foreach($rows as $row){
    $online=$row['last_seen']&&strtotime($row['last_seen'].' UTC')>=time()-75;
    $freshObs=obsFresh(['updated_at'=>$row['obs_at']]);
    $freshFrame=$row['frame_at']&&strtotime($row['frame_at'].' UTC')>=time()-12;
    $enabled=(bool)$row['enabled'];
    $frame=$online&&$enabled&&$freshFrame&&$row['payload']?json_decode($row['payload'],true):null;
    if(!$online)$status='Agent offline';
    elseif(!$enabled)$status='Condivisione non abilitata';
    elseif(!$freshObs)$status='Stato OBS non aggiornato';
    elseif($row['state']==='closed')$status='OBS chiuso';
    elseif($row['state']==='unconfigured')$status='OBS non configurato';
    elseif($row['state']==='unreachable')$status='OBS non raggiungibile';
    elseif(!$frame)$status='In attesa di miniature';
    else $status=match($frame['state']){'ok'=>'Program disponibile','closed'=>'OBS chiuso',default=>'Program non disponibile'};
    if(!$freshObs||in_array($row['state'],['closed','unconfigured','unreachable'],true))$frame=null;
    $out[]=['id'=>$row['id'],'label'=>$row['label'],'status'=>$status,'frame'=>$frame,
        'updated'=>$frame?localDate($row['frame_at']):null,'streaming'=>$freshObs&&$row['state']==='streaming'&&($frame['state']??null)!=='closed'];
}
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['regies'=>$out],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
