<?php
declare(strict_types=1);
// Persistent catalog is for planning, never for authorizing a live command.
function catalogNormalize($raw): ?array {
    if(!is_array($raw))return null;
    $out=[];
    foreach(['profiles','collections'] as $kind){
        $entry=$raw[$kind]??null;
        if($entry===null)continue;
        if(!is_array($entry)||!is_array($entry['names']??null)||!array_is_list($entry['names'])||
           count($entry['names'])<1||count($entry['names'])>32)return null;
        foreach($entry['names'] as $name)if(!obsNameValid($name))return null;
        $date=$entry['observed_utc']??null;
        if(!is_string($date)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?(?:Z|\+00:00)$/D',$date))return null;
        $dt=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s',substr($date,0,19),new DateTimeZone('UTC'));
        $timestamp=$dt&&$dt->format('Y-m-d\TH:i:s')===substr($date,0,19)?$dt->getTimestamp():false;
        if($timestamp===false||$timestamp<946684800||$timestamp>time()+300)return null;
        $out[$kind]=['names'=>array_values(array_unique($entry['names'],SORT_STRING)),
            'observed_at'=>gmdate('Y-m-d H:i:s',min($timestamp,time()))];
    }
    return $out;
}
function catalogHeartbeat(string $id,array $snapshot,?array $details,array $cache): void {
    foreach(['profiles','collections'] as $kind){
        $entry=$cache[$kind]??null;
        if(in_array($snapshot['state'],['ready','streaming','reconnecting'],true)&&!empty($details[$kind]))
            $entry=['names'=>$details[$kind],'observed_at'=>gmdate('Y-m-d H:i:s')];
        if($entry===null)continue;
        q("INSERT INTO sc_obs_catalog(agent_id,kind,payload,observed_at) VALUES(?,?,?,?)
           ON DUPLICATE KEY UPDATE payload=IF(VALUES(observed_at)>=observed_at,VALUES(payload),payload),
           observed_at=GREATEST(observed_at,VALUES(observed_at))",
           [$id,$kind,json_encode($entry['names'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$entry['observed_at']]);
    }
}
function catalogForAgent(string $id): array {
    $out=[];
    foreach(q('SELECT kind,payload,observed_at FROM sc_obs_catalog WHERE agent_id=?',[$id])->fetchAll() as $row){
        $names=json_decode($row['payload'],true);
        if(is_array($names))$out[$row['kind']]=['names'=>$names,'observed_at'=>$row['observed_at']];
    }
    return $out;
}
function multiviewWatching(?string $agent=null): bool {
    if(q('SELECT id FROM sc_multiview_watch WHERE id=1 AND viewed_until>UTC_TIMESTAMP()')->fetchColumn())return true;
    return $agent!==null&&(bool)q('SELECT agent_id FROM sc_obs_switch_watch WHERE agent_id=? AND viewed_until>UTC_TIMESTAMP()',[$agent])->fetchColumn();
}
function multiviewHeartbeat(string $id,bool $enabled,string $state): bool {
    $watching=$enabled&&multiviewWatching($id);
    $clear=!$watching||in_array($state,['closed','unconfigured','unreachable'],true);
    q("INSERT INTO sc_multiview_frames(agent_id,enabled) VALUES(?,?)
       ON DUPLICATE KEY UPDATE enabled=VALUES(enabled),payload=IF(?,NULL,payload),updated_at=IF(?,NULL,updated_at)",
        [$id,(int)$enabled,(int)$clear,(int)$clear]);
    return $watching;
}
function multiviewJpeg($v): bool {
    if(!is_string($v)||strlen($v)>81920||strlen($v)<8)return false;
    $bytes=base64_decode($v,true);
    if($bytes===false||base64_encode($bytes)!==$v||strlen($bytes)>61440||
        !str_starts_with($bytes,"\xff\xd8")||!str_ends_with($bytes,"\xff\xd9"))return false;
    $size=@getimagesizefromstring($bytes);
    return is_array($size)&&$size[2]===IMAGETYPE_JPEG&&$size[0]>0&&$size[0]<=320&&$size[1]>0&&$size[1]<=640;
}
function multiviewNormalize($raw): ?array {
    if(!is_array($raw)||!in_array($raw['state']??null,['ok','closed','unavailable'],true)||
       !in_array($raw['preview_state']??null,['ok','off','unavailable'],true))return null;
    $collection=$raw['collection']??null;
    if($collection!==null&&!obsNameValid($collection))return null;
    $out=['state'=>$raw['state'],'preview_state'=>$raw['preview_state'],'collection'=>$collection];
    foreach(['program','preview'] as $kind){
        $name=$raw[$kind.'_name']??null;$jpeg=$raw[$kind.'_jpeg']??null;
        if($name!==null&&!obsNameValid($name))return null;
        $ok=($kind==='program'?$out['state']:$out['preview_state'])==='ok';
        if($ok&&($name===null||!multiviewJpeg($jpeg)))return null;
        if(!$ok&&$jpeg!==null)return null;
        $out[$kind.'_name']=$name;$out[$kind.'_jpeg']=$jpeg;
    }
    if($out['state']==='closed'&&$out['preview_state']==='ok')return null;
    return $out;
}
