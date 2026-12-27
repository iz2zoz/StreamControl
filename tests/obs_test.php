<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/obs.php';
date_default_timezone_set('UTC');
function check(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$s=['state'=>'ready','recording'=>false,'safe_to_close'=>true,'remote_enabled'=>true];
check(obsSnapshotValid($s),'valid snapshot');
check(!obsSnapshotValid(array_replace($s,['safe_to_close'=>1])),'strict boolean validation');
check(!obsSnapshotValid(array_replace($s,['recording'=>true])),'inconsistent close state rejected');
check(obsAllowed($s,'start_stream')&&obsAllowed($s,'close')&&!obsAllowed($s,'stop_stream'),'ready action gating');
check(!obsAllowed(array_replace($s,['remote_enabled'=>false]),'start_stream'),'remote opt-in required');
check(!obsAllowed($s,'arbitrary_shell'),'unknown actions rejected');
check(obsAllowed(array_replace($s,['state'=>'streaming','safe_to_close'=>false]),'stop_stream'),'active streaming stop permitted');
check(!obsAllowed(array_replace($s,['state'=>'reconnecting','safe_to_close'=>false]),'close'),'reconnecting cannot close');
check(obsFresh(['updated_at'=>gmdate('Y-m-d H:i:s')])&&!obsFresh(['updated_at'=>gmdate('Y-m-d H:i:s',time()-60)]),'stale telemetry blocked');
$d=obsDetailsNormalize(['selection_enabled'=>true,'profiles'=>['HD','UHD'],'collections'=>['Regia'],
    'profile'=>'HD','collection'=>'Regia','stream_kbps'=>6400,'up_kbps'=>7000,'down_kbps'=>1200,
    'congestion_pct'=>1,'stream_skipped_delta'=>0,'password'=>'DO NOT STORE']);
check($d!==null&&!array_key_exists('password',$d),'telemetry allowlist and numeric fields');
check(obsAllowed($s,'set_profile',$d,'UHD')&&!obsAllowed($s,'set_profile',$d,'Unknown'),'profile target from actual catalog');
check(obsAllowed($s,'set_collection',$d,'Regia'),'scene collection from actual catalog');
check(!obsAllowed(array_replace($s,['safe_to_close'=>false]),'set_profile',$d,'HD'),'block profile change with any output active');
check(!obsAllowed($s,'set_profile',array_replace($d,['selection_enabled'=>false]),'HD'),'distinct selection consent');
check(!obsAllowed($s,'set_profile',null,'HD'),'legacy heartbeat has no catalog');
check(obsDetailsNormalize(['selection_enabled'=>true,'profiles'=>[], 'collections'=>[],'up_kbps'=>-1])===null,'negative bandwidth rejected');
check(obsDetailsNormalize(['selection_enabled'=>true,'profiles'=>array_fill(0,33,'x'),'collections'=>[]])===null,'catalog length bounded');
check(obsHealth('streaming',$d)[0]==='Flusso regolare'&&obsHealth('streaming',null)[0]==='Campionamento','known health only');
check(obsHealth('streaming',array_replace($d,['stream_skipped_delta'=>3]))[0]==='Frame saltati','recent skipped frames warning');
