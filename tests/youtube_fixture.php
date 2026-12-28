<?php
declare(strict_types=1);
// Only CI, no OAuth or HTTP. This file is not included in the webapp package.
if(PHP_SAPI!=='cli'||getenv('SC_TEST_MODE')!=='1')exit(1);
$_SERVER['HTTPS']='on';$_SERVER['REQUEST_METHOD']='GET';
require __DIR__.'/../webapp/private/bootstrap.php';
require __DIR__.'/../webapp/private/schedule.php';
require __DIR__.'/../webapp/private/youtube.php';
if($cfg['db_name']!=='streamcontrol_test')throw new RuntimeException('Only CI test database');
ensureYoutubeSchema();
if($argv[1]==='template'){
    $aid=$argv[2];if(!scheduleId($aid))exit(1);
    q('INSERT IGNORE INTO sc_yt_channels(id,title,refresh_secret) VALUES(?,?,?)',['UC_fixture','Canale test',ytSeal('mock-credential')]);
    $tid=randomToken(16);
    q('INSERT INTO sc_yt_templates(id,label,channel_id,agent_id,profile_name,stream_id,default_title,description,privacy,made_for_kids,dvr) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
        [$tid,'Modello test','UC_fixture',$aid,'Offline <profile>','stream_fixture','Messa test','Descrizione','private',0,1]);
    echo $tid;
}elseif($argv[1]==='catalogs'){
    $aid=$argv[2];$tag=$argv[3]??'';if(!scheduleId($aid)||!in_array($tag,['one','two'],true))exit(1);
    $inventory=['streams'=>[['id'=>'key_'.$tag,'title'=>'Key '.$tag,'state'=>'ready','health'=>'good']],
        'playlists'=>[['id'=>'playlist_'.$tag,'title'=>'Playlist '.$tag]]];
    q('INSERT INTO sc_yt_channels(id,title,refresh_secret,inventory,synced_at) VALUES(?,?,?,?,UTC_TIMESTAMP())',
        ['UC_catalog_'.$tag,'Canale catalogo '.$tag,ytSeal('mock-credential'),json_encode($inventory,JSON_THROW_ON_ERROR)]);
    q("INSERT INTO sc_obs_catalog(agent_id,kind,payload,observed_at) VALUES(?,'profiles',?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE payload=VALUES(payload),observed_at=VALUES(observed_at)",
        [$aid,json_encode(['Profile '.$tag],JSON_THROW_ON_ERROR)]);
}elseif($argv[1]==='ready'){
    $id=$argv[2];if(!scheduleId($id))exit(1);
    $r=q('SELECT agent_id FROM sc_schedule_events WHERE id=?',[$id])->fetch();
    if(!$r)exit(1);
    ytReady($id,$r['agent_id'],'ready');
}elseif($argv[1]==='broadcast'){
    $id=$argv[2];if(!scheduleId($id))exit(1);
    $video='fixture_chat_'.$id;
    q('UPDATE sc_yt_jobs SET broadcast_id=? WHERE event_id=?',[$video,$id]);echo $video;
}else exit(1);
