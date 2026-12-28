<?php
declare(strict_types=1);
// Evidence from the last trusted server-side sample. Never issues OBS commands.
const ALERT_KINDS=[
    'agent_offline'=>['Regia offline','warning'],
    'prepare_failed'=>['Preparazione OBS non confermata','critical'],
    'start_failed'=>['Streaming non avviato / non confermato','critical'],
    'stream_interrupted'=>['Streaming interrotto / in riconnessione','critical'],
    'stream_health'=>['Qualità streaming anomala','warning'],
    'youtube_error'=>['YouTube: errore o diretta non pronta','critical'],
    'cron_late'=>['Cron in ritardo o assente','warning']
];
const ALERT_SCAN_GRACE=120;
const ALERT_OVERRIDE_GRACE=240;
function alFresh(?int $at,int $now,int $max=75): bool {return $at!==null&&$at>=$now-$max&&$at<=$now+5;}
function alCronLate(array $settings,int $now): bool {
    return $now-(int)($settings['last_cron']??$settings['created_at'])>(int)$settings['cron_minutes']*60+120;
}
function alKey(string $kind,?string $agent=null,?string $event=null,int $rev=0): string {
    return hash('sha256',implode('|',[$kind,$agent??'',$event??'',(string)$rev]));
}
function alSignal(string $kind,?array $agent,?array $event,?bool $active,string $detail,string $clear='recovered'): array {
    $id=$agent['id']??null;$eid=$event['id']??null;
    return ['key'=>alKey($kind,$id,$eid,(int)($event['revision']??0)),'kind'=>$kind,'agent_id'=>$id,'event_id'=>$eid,
        'agent_label'=>$agent['label']??'','event_label'=>$event['title']??'','active'=>$active,'detail'=>$detail,'clear'=>$clear];
}
function alAgentSignals(array $agent,int $now): array {
    $last=$agent['last_seen_epoch']??$agent['created_epoch'];
    $age=max(0,$now-(int)$last);
    // Offline has hysteresis: an agent must be online (not merely stale) to recover.
    $offline=$age>180?true:($age<=75?false:null);
    $res=[alSignal('agent_offline',$agent,null,$offline,'Nessun heartbeat da '.intdiv($age,60).' min '.($age%60).' s.')];
    $fresh=alFresh(isset($agent['obs_epoch'])?(int)$agent['obs_epoch']:null,$now,35);
    $state=$agent['obs_state']??'';
    $health=null;$detail='Telemetria non recente o incompleta.';$clear='recovered';
    if($fresh&&in_array($state,['closed','ready','unconfigured'],true)){
        $health=false;$detail='Streaming non in corso.';$clear='ended';
    }elseif($fresh&&$state==='reconnecting'){
        $health=true;$detail='OBS segnala una riconnessione dell’encoder.';
    }elseif($fresh&&$state==='streaming'&&alFresh(isset($agent['details_epoch'])?(int)$agent['details_epoch']:null,$now,35)){
        $d=$agent['details']??[];
        $rate=$d['stream_kbps']??null;$lost=$d['stream_skipped_delta']??null;$cong=$d['congestion_pct']??null;
        $health=($cong!==null&&$cong>=50)||($lost!==null&&$lost>0)||($rate!==null&&$rate==0)?true:
            ($cong!==null&&$lost!==null&&$rate!==null?false:null);
        $detail='Congestione '.($cong===null?'—':round($cong,1).'%').' · frame saltati (ultimo campione) '.($lost??'—').' · bitrate '.($rate===null?'—':round($rate).' kb/s').'.';
    }
    $res[]=alSignal('stream_health',$agent,null,$health,$detail,$clear);
    return $res;
}
function alEventSignals(array $agent,array $ev,?array $override,int $now): array {
    $prepare=(int)$ev['prepare_at'];$start=(int)$ev['stream_at'];$stop=(int)$ev['stop_at'];
    $mode=null;$o=$override;
    $oldOverride=$o&&$o['event_id']===$ev['id']&&(int)$o['revision']!==(int)$ev['revision'];
    if($o&&$o['event_id']===$ev['id']&&(int)$o['revision']===(int)$ev['revision']){
        $mode=$o['mode'];$at=(int)$o['at'];$until=(int)$o['until'];
        if($mode==='hold'){$prepare=$start=PHP_INT_MAX;}
        if(in_array($mode,['start','rearm'],true)){
            $prepare=$at;$start=$mode==='rearm'?max($at,$start):$at;
            $stop=$until;
        }
        if($mode==='extend')$stop=$until===0?PHP_INT_MAX:$until;
        if($mode==='stop')$stop=$until;
        // Fault preserves the last effective timing only when available; the journal remains evidence.
    }
    $signals=[];
    $grace=in_array($mode,['start','rearm'],true)?ALERT_OVERRIDE_GRACE:ALERT_SCAN_GRACE;
    $manual=in_array($ev['prepare_code']??'', ['manual','canceled'],true)||in_array($ev['start_code']??'', ['manual','canceled'],true);
    foreach(['prepare'=>['prepare_failed',$prepare],'start'=>['start_failed',$start]] as $phase=>[$kind,$due]){
        $out=$ev[$phase.'_outcome']??null;$code=$ev[$phase.'_code']??null;
        if($manual||$mode==='hold'||$oldOverride){
            $signals[]=alSignal($kind,$agent,$ev,false,'Fase sospesa o presa in controllo manuale.','ended');continue;
        }
        $active=$out==='ok'?false:($out!==null?true:($due!==PHP_INT_MAX&&$now>$due+$grace?true:null));
        $detail=$out===null?'Nessun esito ricevuto entro il margine di '.intdiv($grace,60).' minuti.':($out==='ok'?'Fase eseguita e confermata.':'Esito agente: '.(SCHEDULE_RESULTS[$out]??$out).' · '.(SCHEDULE_CODES[$code]??'verificare registro').'.');
        $signals[]=alSignal($kind,$agent,$ev,$active,$detail);
    }
    // Do not infer a stopped encoder from a lost heartbeat or missing telemetry.
    // The local scheduler must have actually confirmed its start.
    $ended=$manual||$oldOverride||$mode==='hold'||$mode==='stop'||$now>=$stop||($ev['stop_outcome']??null)==='ok';
    $live=($ev['start_outcome']??null)==='ok'&&$now>=(int)($ev['start_observed']??$start)+45;
    $interrupted=null;$detail='Stato locale dello streaming non verificabile.';$clear='recovered';
    if($ended){$interrupted=false;$detail='Finestra streaming conclusa o operatore in controllo.';$clear='ended';}
    elseif($live&&alFresh(isset($agent['obs_epoch'])?(int)$agent['obs_epoch']:null,$now,35)){
        $state=$agent['obs_state']??'';
        if($state==='streaming'){$interrupted=false;$detail='OBS segnala streaming attivo.';}
        elseif(in_array($state,['closed','ready','reconnecting'],true)){$interrupted=true;$detail='Avvio già confermato; OBS ora segnala '.($state==='reconnecting'?'riconnessione':($state==='closed'?'chiuso':'streaming fermo')).'.';}
    }
    $signals[]=alSignal('stream_interrupted',$agent,$ev,$interrupted,$detail,$clear);
    $yt=$ev['yt_status']??null;
    if($yt!==null){
        $remote=$ev['yt_remote_status']??null;
        $remoteBad=$yt==='ready'&&!$ended&&in_array($remote,['complete','missing','revoked'],true);
        $bad=in_array($yt,['error','uncertain'],true)||$remoteBad||(!$ended&&$mode!=='hold'&&$now>(int)$ev['prepare_at']+60&&$yt!=='ready');
        $active=$bad?true:($yt==='ready'||$ended||$yt==='deleted'?false:null);
        $detail=$remoteBad?'Ultimo stato osservato dalle API YouTube: '.$remote.' (inatteso prima dello stop).':($bad?'Stato coda YouTube: '.(YT_LABELS[$yt]??'da verificare').'.':'Nessun errore di armamento rilevato.');
        $signals[]=alSignal('youtube_error',$agent,$ev,$active,$detail,($yt==='ready'&&!$ended?'recovered':'ended'));
    }
    return $signals;
}
function alRule(array $rules,?string $agent,string $kind): array {
    return $rules[$agent??''][$kind]??$rules[''][$kind]??['monitor'=>1,'telegram'=>0,'email'=>0];
}
function alValidAddress(string $address): bool {
    return strlen($address)<=254&&preg_match('/^[!-~]+$/D',$address)===1&&filter_var($address,FILTER_VALIDATE_EMAIL)!==false
        &&!preg_match('/[<>,;"\\\\]/',$address);
}
function alValidToken(string $token): bool {return preg_match('/^[0-9]{5,20}:[A-Za-z0-9_-]{20,100}$/D',$token)===1;}
function alValidChat(string $chat): bool {return preg_match('/^(?:-?[0-9]{1,20}|@[A-Za-z0-9_]{5,64})$/D',$chat)===1;}
