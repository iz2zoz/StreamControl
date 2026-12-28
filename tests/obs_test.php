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
$ctx=['collection'=>'Regia','studio'=>true,'program'=>'Camera','preview'=>'RVM','transition'=>'Fade'];
$sw=['context'=>$ctx,'stable'=>true,'scenes'=>['Camera','RVM','Titolo <test>'],'transitions'=>['Cut','Fade']];
$live=obsDetailsNormalize(array_replace($d,['switch_enabled'=>true,'switcher'=>$sw]));
$stream=array_replace($s,['state'=>'streaming','safe_to_close'=>false]);
check($live!==null&&obsAllowed($stream,'take',$live,'RVM',$ctx),'studio TAKE allowed during streaming with exact preview');
check(obsAllowed($stream,'set_preview',$live,'Titolo <test>',$ctx)&&obsAllowed($stream,'set_transition',$live,'Cut',$ctx),'bounded scene and transition selection');
check(!obsAllowed($stream,'set_program',$live,'RVM',$ctx),'studio mode requires preview and TAKE');
check(!obsAllowed($stream,'take',$live,'Camera',$ctx)&&!obsAllowed($stream,'take',$live,'RVM',array_replace($ctx,['collection'=>'Other'])),'never take unexpected preview/collection');
check(!obsAllowed($stream,'take',$live,'RVM')&&!obsAllowed($stream,'set_preview',$live,'Unknown',$ctx),'context and catalog mandatory');
check(!obsAllowed($stream,'take',array_replace($live,['switch_enabled'=>false]),'RVM',$ctx),'switch permission distinct from encoder permission');
check(!obsAllowed($stream,'take',array_replace($live,['switcher'=>array_replace($sw,['stable'=>false])]),'RVM',$ctx),'transition in progress blocks TAKE');
check(!obsAllowed(array_replace($stream,['state'=>'reconnecting']),'take',$live,'RVM',$ctx),'no switching while reconnecting');
$off=array_replace($ctx,['studio'=>false,'preview'=>null]);
$offDetails=obsDetailsNormalize(array_replace($d,['switch_enabled'=>true,'switcher'=>array_replace($sw,['context'=>$off])]));
check(obsAllowed($stream,'set_program',$offDetails,'RVM',$off)&&!obsAllowed($stream,'take',$offDetails,'RVM',$off),'direct Program only in non-studio mode');
check(obsDetailsNormalize(array_replace($live,['switcher'=>array_replace($sw,['scenes'=>['Camera']])]))===null,'inconsistent live scene catalog rejected');
check(obsDetailsNormalize(array_replace($live,['switcher'=>array_replace($sw,['transitions'=>['Fade','Fade']])]))===null,'ambiguous transition catalog rejected');
check(!obsAllowed($stream,'set_preview',$d,'Camera',$ctx),'older agent cannot authorize switching');
$items=[['scene'=>'Camera','id'=>7,'name'=>'Logo','enabled'=>true],['scene'=>'RVM','id'=>7,'name'=>'Logo','enabled'=>false]];
$extended=obsDetailsNormalize(array_replace($d,['output_control'=>true,'record_enabled'=>true,'switch_enabled'=>true,'source_enabled'=>true,'switcher'=>array_replace($sw,['items'=>$items])]));
check($extended!==null&&obsAllowed($s,'start_record',$extended)&&!obsAllowed($s,'stop_record',$extended),'record capability plus actual output state');
check(obsAllowed(array_replace($stream,['recording'=>true]),'stop_record',$extended),'stop recording on known output');
check(!obsAllowed($s,'start_record',$d)&&!obsAllowed($s,'start_record',array_replace($extended,['record_enabled'=>false])),'no recording without separate local consent');
check(!obsAllowed($s,'start_stream',array_replace($extended,['output_control'=>false]))&&!obsAllowed($stream,'stop_record',array_replace($extended,['output_control'=>false])),'reserved outputs remain blocked');
check(obsAllowed($stream,'hide_source',$extended,'Logo',$ctx,$items[0])&&obsAllowed($stream,'show_source',$extended,'Logo',$ctx,$items[1]),'same source name and item ID in different scenes distinguished');
check(!obsAllowed($stream,'show_source',$extended,'Logo',$ctx,$items[0])&&!obsAllowed($stream,'hide_source',$extended,'Logo',$ctx,array_replace($items[0],['id'=>8])),'stale source state or ID rejected');
check(!obsAllowed($stream,'hide_source',array_replace($extended,['source_enabled'=>false]),'Logo',$ctx,$items[0]),'source permission explicit');
check(obsDetailsNormalize(array_replace($d,['switcher'=>array_replace($sw,['items'=>[$items[0],$items[0]]])]))===null,'duplicate source identity rejected');
