<?php
declare(strict_types=1);

const OBS_ACTIONS=['open'=>'Apri OBS','close'=>'Chiudi OBS','start_stream'=>'Avvia streaming','stop_stream'=>'Termina streaming','start_record'=>'Avvia registrazione','stop_record'=>'Termina registrazione','set_profile'=>'Cambia profilo','set_collection'=>'Cambia raccolta scene','set_preview'=>'Scena in Preview','set_program'=>'Scena in Program','take'=>'TAKE · transizione','set_transition'=>'Cambia transizione','show_source'=>'Mostra sorgente','hide_source'=>'Nascondi sorgente','mute_input'=>'Mute audio','unmute_input'=>'Riattiva audio','set_input_volume'=>'Modifica volume audio'];
const OBS_STATES=['unconfigured'=>'Non configurato','closed'=>'Chiuso','ready'=>'Pronto','streaming'=>'In streaming','reconnecting'=>'Riconnessione','unreachable'=>'Aperto / WebSocket non raggiungibile','blocked'=>'Controllo non disponibile','busy'=>'Operazione in corso'];
const OBS_OUTCOMES=['success'=>'Completato','rejected'=>'Rifiutato','uncertain'=>'Esito da verificare','canceled'=>'Annullato'];
const OBS_RESULTS=['verified'=>'Stato richiesto verificato','already'=>'Stato già raggiunto','not_allowed'=>'Condizioni di sicurezza non soddisfatte','connection'=>'OBS WebSocket non disponibile','timeout'=>'Tempo scaduto; verifica OBS','error'=>'Errore locale, verifica OBS','disabled'=>'Controllo remoto disattivato','changed'=>'Stato o autorizzazioni cambiati','canceled'=>'Annullato prima dell’invio'];
function ensureObsSchema(): void {
    global $db;
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_obs_status','sc_obs_commands','sc_obs_details','sc_obs_command_targets','sc_obs_catalog','sc_multiview_watch','sc_multiview_frames','sc_obs_switch_context','sc_obs_switch_watch')")->fetchColumn();
    if($n===9)return;
    foreach(explode(';',(string)file_get_contents(__DIR__.'/obs_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
}
function obsSnapshotValid($v): bool {
    return is_array($v) && is_string($v['state']??null) && isset(OBS_STATES[$v['state']])
        && is_bool($v['recording']??null) && is_bool($v['safe_to_close']??null) && is_bool($v['remote_enabled']??null)
        && (!$v['recording'] || in_array($v['state'],['ready','streaming','reconnecting'],true))
        && (!$v['safe_to_close'] || ($v['state']==='ready'&&!$v['recording']));
}
function obsSelection(string $action): bool {return in_array($action,['set_profile','set_collection'],true);}
function obsNameValid($name): bool {
    return is_string($name)&&trim($name)!==''&&strlen($name)<=128&&preg_match('//u',$name)===1&&!preg_match('/[\x00-\x1f\x7f]/',$name);
}
function obsOutputAction(string $action): bool {return in_array($action,['start_stream','stop_stream','start_record','stop_record'],true);}
function obsSourceAction(string $action): bool {return in_array($action,['show_source','hide_source'],true);}
function obsAudioAction(string $action): bool {return in_array($action,['mute_input','unmute_input','set_input_volume'],true);}
function obsAudioDb($v): bool {return (is_int($v)||is_float($v))&&is_finite((float)$v)&&$v>=-100&&$v<=26;}
function obsAudioInput($raw): ?array {
    if(!is_array($raw)||!obsNameValid($raw['name']??null)||!obsAudioDb($raw['db']??null)||!is_bool($raw['muted']??null))return null;
    $uuid=$raw['uuid']??null;
    if($uuid!==null&&(!is_string($uuid)||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD',$uuid)))return null;
    return ['name'=>$raw['name'],'uuid'=>$uuid,'db'=>(float)$raw['db'],'muted'=>$raw['muted']];
}
function obsAudioCommand($raw): ?array {
    $out=obsAudioInput($raw);if(!$out)return null;
    $value=$raw['value_db']??null;if($value!==null&&!obsAudioDb($value))return null;
    $out['value_db']=$value===null?null:(float)$value;return $out;
}
function obsAudioNormalize($raw): ?array {
    if(!is_array($raw)||!array_is_list($raw)||count($raw)>32)return null;
    $result=[];$seen=[];
    foreach($raw as $v){
        $input=obsAudioInput($v);if(!$input||isset($seen[$input['name']]))return null;
        $peak=$v['peak_db']??null;if($peak!==null&&!obsAudioDb($peak))return null;
        $seen[$input['name']]=true;$input['peak_db']=$peak===null?null:(float)$peak;$result[]=$input;
    }
    return $result;
}
function obsAudioAllowed(?array $details,string $action,string $target,?array $command): bool {
    if(empty($details['audio_enabled'])||!$command||$command['name']!==$target)return false;
    $expected=obsAudioInput($command);if(!$expected)return false;
    $found=false;foreach($details['audio']??[] as $input)
        if(obsAudioInput($input)===$expected){$found=true;break;}
    if(!$found)return false;
    $value=$command['value_db']??null;
    return match($action){
        'mute_input'=>$value===null&&!$expected['muted'],
        'unmute_input'=>$value===null&&$expected['muted'],
        'set_input_volume'=>obsAudioDb($value)&&abs($value-$expected['db'])>=0.099,
        default=>false
    };
}
function obsSwitchAction(string $action): bool {return obsAudioAction($action)||obsSourceAction($action)||in_array($action,['set_preview','set_program','take','set_transition'],true);}
function obsSceneItem($raw): ?array {
    if(!is_array($raw)||!obsNameValid($raw['scene']??null)||!obsNameValid($raw['name']??null)||
       !is_int($raw['id']??null)||$raw['id']<0||$raw['id']>2147483647||!is_bool($raw['enabled']??null))return null;
    return ['scene'=>$raw['scene'],'id'=>$raw['id'],'name'=>$raw['name'],'enabled'=>$raw['enabled']];
}
function obsSwitchContext($raw): ?array {
    if(!is_array($raw)||!is_bool($raw['studio']??null))return null;
    foreach(['collection','program','transition'] as $key)if(!obsNameValid($raw[$key]??null))return null;
    $preview=$raw['preview']??null;
    if($raw['studio']?!obsNameValid($preview):$preview!==null)return null;
    return ['collection'=>$raw['collection'],'studio'=>$raw['studio'],'program'=>$raw['program'],'preview'=>$preview,'transition'=>$raw['transition']];
}
function obsSwitchNormalize($raw): ?array {
    if(!is_array($raw)||!is_bool($raw['stable']??null)||!($context=obsSwitchContext($raw['context']??null)))return null;
    $out=['context'=>$context,'stable'=>$raw['stable']];
    foreach(['scenes'=>64,'transitions'=>32] as $key=>$limit){
        $list=$raw[$key]??null;
        if(!is_array($list)||!array_is_list($list)||count($list)<1||count($list)>$limit)return null;
        foreach($list as $name)if(!obsNameValid($name))return null;
        if(count(array_unique($list,SORT_STRING))!==count($list))return null;
        $out[$key]=$list;
    }
    if(!in_array($context['program'],$out['scenes'],true)||
        ($context['studio']&&!in_array($context['preview'],$out['scenes'],true))||
        !in_array($context['transition'],$out['transitions'],true))return null;
    $items=$raw['items']??null;$out['items']=null;
    if($items!==null){
        if(!is_array($items)||!array_is_list($items)||count($items)>128)return null;
        $out['items']=[];$seen=[];
        foreach($items as $rawItem){
            $item=obsSceneItem($rawItem);
            if(!$item||($item['scene']!==$context['program']&&(!$context['studio']||$item['scene']!==$context['preview'])))return null;
            $key=$item['scene']."|".$item['id'];if(isset($seen[$key]))return null;$seen[$key]=true;
            $out['items'][]=$item;
        }
    }
    return $out;
}
// A switch command expires more quickly than encoder lifecycle commands.
function obsSwitchAllowed(array $snapshot,?array $details,string $action,?string $target,?array $context,?array $item=null,?array $audio=null): bool {
    if(!in_array($snapshot['state'],['ready','streaming'],true)||empty($snapshot['remote_enabled'])||
       empty($details['switch_enabled'])||!obsNameValid($target)||$context===null)return false;
    $sw=$details['switcher']??null;
    if(!$sw||!$sw['stable']||$sw['context']!==$context)return false;
    if(obsAudioAction($action))return $item===null&&obsAudioAllowed($details,$action,$target,$audio);
    if($audio!==null)return false;
    if(obsSourceAction($action)){
        return !empty($details['source_enabled'])&&$item!==null&&$target===$item['name']&&
            $item['enabled']!==($action==='show_source')&&in_array($item,$sw['items']??[],true);
    }
    if($item!==null)return false;
    return match($action){
        'set_preview'=>$context['studio']&&$target!==$context['preview']&&in_array($target,$sw['scenes'],true),
        'set_program'=>!$context['studio']&&$target!==$context['program']&&in_array($target,$sw['scenes'],true),
        'take'=>$context['studio']&&$target===$context['preview']&&$target!==$context['program']&&in_array($target,$sw['scenes'],true),
        'set_transition'=>$target!==$context['transition']&&in_array($target,$sw['transitions'],true),
        default=>false
    };
}
// Allowlist the latest telemetry; never persist arbitrary keys or OBS settings.
function obsDetailsNormalize($raw): ?array {
    if(!is_array($raw)||!is_bool($raw['selection_enabled']??null))return null;
    $d=['selection_enabled'=>$raw['selection_enabled']];
    $output=$raw['output_control']??null;$record=$raw['record_enabled']??false;$source=$raw['source_enabled']??false;
    if(($output!==null&&!is_bool($output))||!is_bool($record)||!is_bool($source))return null;
    $d['output_control']=$output;$d['record_enabled']=$record;$d['source_enabled']=$source;
    $enabled=$raw['switch_enabled']??false;
    if(!is_bool($enabled))return null;
    $switcher=$raw['switcher']??null;
    $d['switch_enabled']=$enabled;
    $d['switcher']=$switcher===null?null:obsSwitchNormalize($switcher);
    if($switcher!==null&&$d['switcher']===null)return null;
    if($d['switcher']===null)$d['switch_enabled']=false;
    if(!$d['switch_enabled']||($d['switcher']['items']??null)===null)$d['source_enabled']=false;
    $audioEnabled=$raw['audio_enabled']??false;
    if(!is_bool($audioEnabled))return null;
    $rawAudio=$raw['audio']??null;$d['audio']=$rawAudio===null?null:obsAudioNormalize($rawAudio);
    if($rawAudio!==null&&$d['audio']===null)return null;
    $d['audio_enabled']=$audioEnabled&&$d['switch_enabled']&&$d['audio']!==null;
    if($d['switcher']===null)$d['audio']=null;
    foreach(['profile','collection','nic'] as $name){
        $v=$raw[$name]??null;
        if($v!==null&&!obsNameValid($v))return null;
        $d[$name]=$v;
    }
    foreach(['profiles','collections'] as $key){
        $list=$raw[$key]??null;
        if(!is_array($list)||!array_is_list($list)||count($list)>32)return null;
        foreach($list as $v)if(!obsNameValid($v))return null;
        $d[$key]=array_values(array_unique($list,SORT_STRING));
    }
    $limits=['stream_kbps'=>100000000,'up_kbps'=>100000000,'down_kbps'=>100000000,'congestion_pct'=>100,
        'cpu_pct'=>100,'memory_mb'=>10000000,'fps'=>1000,'render_ms'=>100000];
    foreach($limits as $key=>$max){
        $v=$raw[$key]??null;
        if($v!==null&&(!(is_float($v)||is_int($v))||!is_finite((float)$v)||$v<0||$v>$max))return null;
        $d[$key]=$v;
    }
    foreach(['stream_seconds','stream_skipped','stream_frames','stream_skipped_delta','render_skipped','encode_skipped'] as $key){
        $v=$raw[$key]??null;
        if($v!==null&&(!is_int($v)||$v<0||$v>9000000000000000))return null;
        $d[$key]=$v;
    }
    return $d;
}
function obsDecodeDetails(?array $row): ?array {
    if(!obsFresh($row)||!is_string($row['payload']??null))return null;
    try{return obsDetailsNormalize(json_decode($row['payload'],true,8,JSON_THROW_ON_ERROR));}
    catch(JsonException $ex){return null;}
}
function obsMetric(?array $details,string $field,string $unit='',int $digits=1): string {
    $value=$details[$field]??null;
    return $value===null?'—':number_format((float)$value,$digits,',','.').($unit!==''?' '.$unit:'');
}
function obsRate(?array $details,string $field): string {
    $value=$details[$field]??null;
    return $value===null?'—':number_format((float)$value/1000,2,',','.').' Mb/s';
}
function obsDuration(?array $details): string{
    $value=$details['stream_seconds']??null;
    if($value===null)return '—';
    return sprintf('%02d:%02d:%02d',intdiv($value,3600),intdiv($value%3600,60),$value%60);
}
function obsHealth(string $state,?array $details): array {
    if($state==='reconnecting')return ['Riconnessione','stale'];
    if($state!=='streaming')return ['—','offline'];
    $rate=$details['stream_kbps']??null;$loss=$details['stream_skipped_delta']??null;$congestion=$details['congestion_pct']??null;
    if($congestion!==null&&$congestion>=50)return ['Congestione','stale'];
    if($loss!==null&&$loss>0)return ['Frame saltati','stale'];
    if($rate!==null&&$rate==0)return ['Flusso assente','stale'];
    if($rate===null||$loss===null||$congestion===null)return ['Campionamento','stale'];
    return ['Flusso regolare','online'];
}
function obsFresh(?array $s): bool {
    return $s!==null && !empty($s['updated_at']) && strtotime($s['updated_at'].' UTC')>=time()-35;
}
function obsAllowed(array $s,string $action,?array $details=null,?string $target=null,?array $context=null,?array $item=null,?array $audio=null): bool {
    if(empty($s['remote_enabled']))return false;
    if(obsSwitchAction($action))return obsSwitchAllowed($s,$details,$action,$target,$context,$item,$audio);
    if($context!==null||$item!==null||$audio!==null)return false;
    if(obsSelection($action))return $s['state']==='ready'&&(bool)$s['safe_to_close']&&!(bool)$s['recording']
        && !empty($details['selection_enabled'])&&obsNameValid($target)&&in_array($target,$details[$action==='set_profile'?'profiles':'collections']??[],true);
    if($target!==null)return false;
    // Absent permission means an older agent; keep existing stream commands compatible.
    // Recording requires explicit capability/consent from a new agent.
    if(obsOutputAction($action)&&($details['output_control']??null)===false)return false;
    if(in_array($action,['start_record','stop_record'],true)&&
       (($details['output_control']??null)!==true||empty($details['record_enabled'])))return false;
    return match($action) {
        'open'=>$s['state']==='closed',
        'close'=>$s['state']==='ready'&&(bool)$s['safe_to_close']&&!(bool)$s['recording'],
        'start_stream'=>$s['state']==='ready',
        'stop_stream'=>in_array($s['state'],['streaming','reconnecting'],true),
        'start_record'=>in_array($s['state'],['ready','streaming','reconnecting'],true)&&!(bool)$s['recording'],
        'stop_record'=>in_array($s['state'],['ready','streaming','reconnecting'],true)&&(bool)$s['recording'],
        default=>false
    };
}
function obsPending(string $agent): array|false {
    return q("SELECT * FROM sc_obs_commands WHERE agent_id=? AND outcome IS NULL AND
       ((dispatched_at IS NULL AND expires_at>UTC_TIMESTAMP()) OR
        (dispatched_at IS NOT NULL AND dispatched_at>DATE_SUB(UTC_TIMESTAMP(),INTERVAL 120 SECOND)))
        ORDER BY created_at DESC LIMIT 1",[$agent])->fetch();
}
function obsCommandLabel(array $c): string {
    if($c['outcome']!==null)return OBS_OUTCOMES[$c['outcome']]??'Esito sconosciuto';
    if($c['dispatched_at']!==null)return strtotime($c['dispatched_at'].' UTC')<time()-120?'Esito non ricevuto':'Inviato all’agent';
    return strtotime($c['expires_at'].' UTC')<=time()?'Scaduto senza invio':'In attesa';
}
// Called inside heartbeat transaction while the agent row is locked.
function obsHeartbeat(string $id,array $snapshot,?array $result,?array $details=null): ?array {
    if($result!==null){
        $n=q("UPDATE sc_obs_commands SET outcome=?,result_code=?,finished_at=UTC_TIMESTAMP()
             WHERE id=? AND agent_id=? AND dispatched_at IS NOT NULL AND outcome IS NULL",
             [$result['outcome'],$result['result_code'],$result['id'],$id])->rowCount();
        if($n)audit('agent:'.$id,'obs.'.$result['outcome'],$result['id']);
    }
    q("INSERT INTO sc_obs_status(agent_id,state,recording,safe_to_close,remote_enabled,updated_at)
       VALUES(?,?,?,?,?,UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE state=VALUES(state),recording=VALUES(recording),
       safe_to_close=VALUES(safe_to_close),remote_enabled=VALUES(remote_enabled),updated_at=VALUES(updated_at)",
       [$id,$snapshot['state'],(int)$snapshot['recording'],(int)$snapshot['safe_to_close'],(int)$snapshot['remote_enabled']]);
    // Cross-check optional fields against the observed state; network is independent from OBS.
    if($details!==null){
        if(!$snapshot['remote_enabled']){$details['selection_enabled']=false;$details['switch_enabled']=false;$details['source_enabled']=false;$details['output_control']=false;$details['record_enabled']=false;$details['audio_enabled']=false;$details['audio']=null;}
        if(!in_array($snapshot['state'],['ready','streaming'],true)){$details['switch_enabled']=false;$details['source_enabled']=false;$details['audio_enabled']=false;$details['audio']=null;}
        if(!in_array($snapshot['state'],['ready','streaming','reconnecting'],true)){
            $details['switcher']=null;$details['output_control']=false;
            $details['profile']=$details['collection']=null;$details['profiles']=$details['collections']=[];
            foreach(['cpu_pct','memory_mb','fps','render_ms','render_skipped','encode_skipped'] as $k)$details[$k]=null;
        }
        if(!in_array($snapshot['state'],['streaming','reconnecting'],true))
            foreach(['stream_seconds','congestion_pct','stream_skipped','stream_frames'] as $k)$details[$k]=null;
        if($snapshot['state']!=='streaming')$details['stream_kbps']=$details['stream_skipped_delta']=null;
        if($details['nic']===null)$details['up_kbps']=$details['down_kbps']=null;
    }
    // Keep only latest details. A legacy/partial heartbeat cannot leave a previous catalog actionable.
    if($details===null)q('DELETE FROM sc_obs_details WHERE agent_id=?',[$id]);
    else q("INSERT INTO sc_obs_details(agent_id,payload,updated_at) VALUES(?,?,UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE payload=VALUES(payload),updated_at=VALUES(updated_at)",
        [$id,json_encode($details,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);
    // Never deliver an accepted command twice. No fallback to a later retry after a timeout.
    $c=q("SELECT * FROM sc_obs_commands WHERE agent_id=? AND dispatched_at IS NULL AND outcome IS NULL
          AND expires_at>UTC_TIMESTAMP() ORDER BY created_at,id LIMIT 1 FOR UPDATE",[$id])->fetch();
    if(!$c)return null;
    $targetRow=q('SELECT target_name FROM sc_obs_command_targets WHERE command_id=?',[$c['id']])->fetch();
    $target=$targetRow?$targetRow['target_name']:null;
    $context=null;$item=null;$audio=null;
    if(obsSwitchAction($c['action'])){
        $payload=q('SELECT payload FROM sc_obs_switch_context WHERE command_id=?',[$c['id']])->fetchColumn();
        if(is_string($payload)){
            $data=json_decode($payload,true,8);
            if(obsAudioAction($c['action'])){
                $context=obsSwitchContext($data['context']??null);$audio=obsAudioCommand($data['audio']??null);
            }elseif(obsSourceAction($c['action'])){
                $context=obsSwitchContext($data['context']??null);$item=obsSceneItem($data['item']??null);
            }else $context=obsSwitchContext($data);
        }
    }
    $shortOutput=obsOutputAction($c['action'])&&strtotime($c['expires_at'].' UTC')-strtotime($c['created_at'].' UTC')<=15;
    $actor=q('SELECT role,enabled,reset_required,auth_version FROM sc_users WHERE id=?',[$c['actor_id']])->fetch();
    if(!$actor || !$actor['enabled'] || $actor['reset_required'] || !in_array($actor['role'],['admin','operator'],true)
         || (string)$actor['auth_version']!==(string)$c['actor_version'] || ($shortOutput&&($details['output_control']??null)!==true) || !obsAllowed($snapshot,$c['action'],$details,$target,$context,$item,$audio)){
        q("UPDATE sc_obs_commands SET outcome='canceled',result_code='changed',finished_at=UTC_TIMESTAMP() WHERE id=?",[$c['id']]);
        audit('agent:'.$id,'obs.canceled',$c['id']);return null;
    }
    q("UPDATE sc_obs_commands SET dispatched_at=UTC_TIMESTAMP() WHERE id=?",[$c['id']]);
    audit('agent:'.$id,'obs.dispatched',$c['id']);
    $command=['id'=>$c['id'],'action'=>$c['action']];if($target!==null)$command['target']=$target;if($context!==null){$command['switch_context']=$context;$command['switch_expires_at']=strtotime($c['expires_at'].' UTC');}if($item!==null)$command['source_item']=$item;if($audio!==null)$command['audio_command']=$audio;if($shortOutput)$command['switch_expires_at']=strtotime($c['expires_at'].' UTC');return $command;
}
