<?php
declare(strict_types=1);
// Reporting is observational only. No OBS commands, scheduler writes, keys or raw payloads.
const REPORT_RETENTION=[30,90,180,365,730];
const REPORT_GAP=90;
const REPORT_SAMPLE=30;
const REPORT_ENDS=['observed_stop'=>'Fine osservata','early_stop'=>'Fine anticipata osservata','lost_contact'=>'Fine non confermata','restart'=>'Possibile nuovo avvio','active'=>'In osservazione'];
const REPORT_EVENT_STATES=['completed'=>'Start e stop verificati','running'=>'Avvio verificato','not_started'=>'Avvio non riuscito / saltato','uncertain'=>'Esito da verificare','missing'=>'Esito non ricevuto','waiting'=>'Attesa esito','canceled'=>'Annullato'];
function ensureReportSchema(): void {
    global $db;
    $n=(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('sc_report_settings','sc_report_sessions','sc_report_track')")->fetchColumn();
    if($n!==3){
        foreach(explode(';',(string)file_get_contents(__DIR__.'/report_schema.sql')) as $sql)if(trim($sql)!=='')$db->exec($sql);
    }
    // A separate insert is retry-safe after even a partially completed installation.
    if(!q('SELECT id FROM sc_report_settings WHERE id=1')->fetchColumn())q('INSERT IGNORE INTO sc_report_settings(id) VALUES(1)');
}
function reportSettings(): array {return q('SELECT retention_days,last_cleanup FROM sc_report_settings WHERE id=1')->fetch();}
function reportNumber($v,float $max): ?float {
    return (is_int($v)||is_float($v))&&is_finite((float)$v)&&$v>=0&&$v<=$max?(float)$v:null;
}
function reportCounter($v): ?int {return is_int($v)&&$v>=0&&$v<=9000000000000000?$v:null;}
function reportActive(string $state): bool {return in_array($state,['streaming','reconnecting'],true);}
function reportOrigin(string $state,?array $details,int $at): ?int {
    $s=reportCounter($details['stream_seconds']??null);
    // Extremely old/invalid durations are not used to associate a broadcast.
    return $state==='streaming'&&$s!==null&&$s<=31*86400?$at-$s:null;
}
function reportEndReason(array $row,string $state,?int $origin,int $at): ?string {
    if($at-(int)$row['last_seen']>REPORT_GAP)return 'lost_contact';
    if(in_array($state,['ready','closed'],true))return 'observed_stop';
    // Duration-derived origin is approximate; allow for cached observations.
    if($origin!==null&&$row['origin_at']!==null&&abs($origin-(int)$row['origin_at'])>30)return 'restart';
    if($origin!==null&&$row['origin_at']===null&&$origin>(int)$row['first_seen']+30)return 'restart';
    return null;
}
function reportInitial(string $agent,string $state,int $at,?int $origin): array {
    return ['id'=>randomToken(16),'agent_id'=>$agent,'origin_at'=>$origin,'first_seen'=>$at,'last_seen'=>$at,
        'last_state'=>$state,'reconnects'=>0,'last_sample'=>null,'samples'=>0,'bitrate_n'=>0,'bitrate_sum'=>0.0,
        'bitrate_min'=>null,'bitrate_max'=>null,'congestion_n'=>0,'congestion_sum'=>0.0,'congestion_max'=>null,
        'last_skipped'=>null,'last_frames'=>null,'skipped_delta'=>0,'frames_delta'=>0,'counter_n'=>0];
}
// Pure aggregation. Samples closer than 30s update liveness, not averages.
function reportAdvance(array $r,string $state,?array $d,int $at,?int $origin): array {
    if($r['origin_at']===null&&$origin!==null)$r['origin_at']=$origin;
    if($state==='reconnecting'&&($r['last_state']!=='reconnecting'||(int)$r['samples']===0))$r['reconnects']=(int)$r['reconnects']+1;
    $r['last_state']=$state;$r['last_seen']=$at;
    if($r['last_sample']!==null&&$at-(int)$r['last_sample']<REPORT_SAMPLE)return $r;
    $r['last_sample']=$at;$r['samples']=(int)$r['samples']+1;
    if($state==='streaming'){
        $bitrate=reportNumber($d['stream_kbps']??null,100000000);
        if($bitrate!==null){
            $r['bitrate_n']=(int)$r['bitrate_n']+1;$r['bitrate_sum']=(float)$r['bitrate_sum']+$bitrate;
            $r['bitrate_min']=$r['bitrate_min']===null?$bitrate:min((float)$r['bitrate_min'],$bitrate);
            $r['bitrate_max']=$r['bitrate_max']===null?$bitrate:max((float)$r['bitrate_max'],$bitrate);
        }
    }
    $congestion=reportNumber($d['congestion_pct']??null,100);
    if($congestion!==null){
        $r['congestion_n']=(int)$r['congestion_n']+1;$r['congestion_sum']=(float)$r['congestion_sum']+$congestion;
        $r['congestion_max']=$r['congestion_max']===null?$congestion:max((float)$r['congestion_max'],$congestion);
    }
    // Use cumulative paired counters, not a sum of instantaneous heartbeat deltas.
    // Missing / reset / inconsistent pairs never become fabricated lost frames.
    $skipped=reportCounter($d['stream_skipped']??null);$frames=reportCounter($d['stream_frames']??null);
    $a=$r['last_skipped'];$b=$r['last_frames'];
    if($skipped!==null&&$frames!==null&&$skipped<=$frames){
        if($a!==null&&$b!==null&&$skipped>=(int)$a&&$frames>=(int)$b){
            $ds=$skipped-(int)$a;$df=$frames-(int)$b;
            if($ds<=$df&&$r['skipped_delta']<=PHP_INT_MAX-$ds&&$r['frames_delta']<=PHP_INT_MAX-$df){
                $r['skipped_delta']=(int)$r['skipped_delta']+$ds;$r['frames_delta']=(int)$r['frames_delta']+$df;$r['counter_n']=(int)$r['counter_n']+1;
            }
        }
        $r['last_skipped']=$skipped;$r['last_frames']=$frames;
    }else{$r['last_skipped']=$r['last_frames']=null;}
    return $r;
}
const REPORT_FIELDS=['origin_at','first_seen','last_seen','last_state','reconnects','last_sample','samples','bitrate_n','bitrate_sum','bitrate_min','bitrate_max','congestion_n','congestion_sum','congestion_max','last_skipped','last_frames','skipped_delta','frames_delta','counter_n'];
function reportPersist(array $r,bool $insert): void {
    $values=[];foreach(REPORT_FIELDS as $k)$values[]=$r[$k];
    if($insert)q('INSERT INTO sc_report_sessions(id,agent_id,'.implode(',',REPORT_FIELDS).') VALUES('.implode(',',array_fill(0,count(REPORT_FIELDS)+2,'?')).')',[$r['id'],$r['agent_id'],...$values]);
    else q('UPDATE sc_report_sessions SET '.implode(',',array_map(static fn($k)=>$k.'=?',REPORT_FIELDS)).' WHERE id=? AND ended_at IS NULL',[...$values,$r['id']]);
}
// Called only AFTER successful authenticated heartbeat commit. Per-agent report
// lock serializes observations; older/repeated same-second deliveries are ignored.
// No migration inside the command/scheduler transaction.
function reportObserve(string $agent,string $state,?array $details,int $at): void {
    global $db;
    ensureReportSchema();
    $db->beginTransaction();
    try{
        q('INSERT IGNORE INTO sc_report_track(agent_id) VALUES(?)',[$agent]);
        $track=q('SELECT last_at,session_id FROM sc_report_track WHERE agent_id=? FOR UPDATE',[$agent])->fetch();
        if(!$track||$at<=(int)$track['last_at']){$db->commit();return;}
        $row=$track['session_id']?q('SELECT * FROM sc_report_sessions WHERE id=? AND agent_id=? AND ended_at IS NULL FOR UPDATE',[$track['session_id'],$agent])->fetch():false;
        $origin=reportOrigin($state,$details,$at);
        if($row&&($reason=reportEndReason($row,$state,$origin,$at))!==null){
            // A missing connection does not tell us when (or whether) OBS stopped.
            $end=$reason==='observed_stop'?$at:(int)$row['last_seen'];
            q('UPDATE sc_report_sessions SET ended_at=?,end_reason=? WHERE id=?',[$end,$reason,$row['id']]);$row=false;
        }
        if(reportActive($state)){
            $new=!$row;$row=$row?:reportInitial($agent,$state,$at,$origin);
            reportPersist(reportAdvance($row,$state,$details,$at,$origin),$new);
        }
        q('UPDATE sc_report_track SET last_at=?,session_id=? WHERE agent_id=?',[$at,$row?$row['id']:null,$agent]);
        $db->commit();
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function reportFailure(Throwable $e): void {error_log('StreamControl reporting: '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());}
function reportMaintenance(?int $clock=null): array {
    global $db;
    ensureReportSchema();$now=$clock??time();$db->beginTransaction();
    try{
        $s=q('SELECT retention_days,last_cleanup FROM sc_report_settings WHERE id=1 FOR UPDATE')->fetch();
        $closed=q("UPDATE sc_report_sessions SET ended_at=last_seen,end_reason='lost_contact' WHERE ended_at IS NULL AND last_seen<? ORDER BY last_seen LIMIT 500",[$now-REPORT_GAP])->rowCount();
        $days=(int)$s['retention_days'];if(!in_array($days,REPORT_RETENTION,true))$days=180;
        // Bound each pass. Drain backlog across successive cron runs.
        $deleted=q('DELETE FROM sc_report_sessions WHERE ended_at IS NOT NULL AND ended_at<? ORDER BY ended_at LIMIT 500',[$now-$days*86400])->rowCount();
        q('UPDATE sc_report_settings SET last_cleanup=? WHERE id=1',[$now]);$db->commit();
        return ['closed'=>$closed,'deleted'=>$deleted];
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
function reportSessionState(array $row,int $now): string {
    return $row['end_reason']??($now-(int)$row['last_seen']>REPORT_GAP?'lost_contact':'active');
}
function reportMean(array $row,string $prefix): ?float {
    return (int)$row[$prefix.'_n']>0?(float)$row[$prefix.'_sum']/(int)$row[$prefix.'_n']:null;
}
function reportCsvText($v): string {
    $s=(string)($v??'');
    // Spreadsheet formula injection, including leading Unicode whitespace/control characters.
    return preg_match('/^[\p{Z}\p{Cf}\s\x00-\x1f]*[=+\-@]/u',$s)||preg_match('/^[\x00-\x1f]/',$s)?"'".$s:$s;
}

// Date-only filters in configured local timezone; upper limit exclusive even on DST days.
function reportRange($from,$to,DateTimeZone $zone,int $now): array {
    $today=(new DateTimeImmutable('@'.$now))->setTimezone($zone)->setTime(0,0);
    $from=is_string($from)?$from:$today->modify('-29 days')->format('Y-m-d');
    $to=is_string($to)?$to:$today->format('Y-m-d');
    if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$to))throw new DomainException('Date non valide.');
    $a=DateTimeImmutable::createFromFormat('!Y-m-d',$from,$zone);
    $b=DateTimeImmutable::createFromFormat('!Y-m-d',$to,$zone);
    if(!$a||!$b||$a->format('Y-m-d')!==$from||$b->format('Y-m-d')!==$to||$a>$b||$a->diff($b)->days>729||$from<'2000-01-01'||$to>'2100-01-01')
        throw new DomainException('Intervallo non valido: scegli al massimo 730 giorni.');
    return [$from,$to,$a->getTimestamp(),$b->modify('+1 day')->getTimestamp()];
}
// Match to an actual verified scheduler Start, not to an overlapping planned time.
// The association is intentionally approximate and only unique matches are shown.
const REPORT_SESSION_JOIN=" FROM sc_report_sessions s JOIN sc_agents a ON a.id=s.agent_id
 LEFT JOIN sc_schedule_events e ON e.id=(SELECT CASE WHEN COUNT(*)=1 THEN MAX(se.id) ELSE NULL END
    FROM sc_schedule_events se JOIN sc_schedule_results sr ON sr.event_id=se.id AND sr.revision=se.revision AND sr.phase='start'
    WHERE se.agent_id=s.agent_id AND se.canceled=0 AND sr.outcome='ok' AND sr.code='verified'
      AND sr.observed_at BETWEEN s.origin_at-15 AND s.origin_at+60)
 LEFT JOIN sc_yt_jobs j ON j.event_id=e.id LEFT JOIN sc_yt_templates t ON t.id=j.template_id LEFT JOIN sc_yt_channels c ON c.id=t.channel_id";
const REPORT_EVENT_JOIN=" FROM sc_schedule_events e JOIN sc_agents a ON a.id=e.agent_id
 LEFT JOIN sc_schedule_results sr ON sr.event_id=e.id AND sr.revision=e.revision AND sr.phase='start'
 LEFT JOIN sc_schedule_results er ON er.event_id=e.id AND er.revision=e.revision AND er.phase='stop'
 LEFT JOIN sc_yt_jobs j ON j.event_id=e.id LEFT JOIN sc_yt_templates t ON t.id=j.template_id LEFT JOIN sc_yt_channels c ON c.id=t.channel_id";
function reportQuery(string $view,int $begin,int $end,string $agent,string $channel,string $status,int $now): array {
    if($view==='sessions'){
        $where=['s.first_seen>=?','s.first_seen<?'];$params=[$begin,$end];
        if($agent!=='all'){$where[]='s.agent_id=?';$params[]=$agent;}
        if($channel==='none')$where[]='c.id IS NULL';
        elseif($channel!=='all'){$where[]='c.id=?';$params[]=$channel;}
        $state="CASE WHEN s.end_reason='observed_stop' AND e.stop_at IS NOT NULL AND s.ended_at<e.stop_at-60 THEN 'early_stop' WHEN s.end_reason IS NOT NULL THEN s.end_reason WHEN s.last_seen<".($now-REPORT_GAP)." THEN 'lost_contact' ELSE 'active' END";
        $select="SELECT s.*,a.label AS regia,e.title,e.id AS event_id,c.title AS channel,c.id AS channel_id,j.broadcast_id,$state AS report_state,(s.last_seen-s.first_seen) AS observed_seconds".REPORT_SESSION_JOIN.' WHERE '.implode(' AND ',$where);
    }elseif($view==='events'){
        $where=['e.start_at>=?','e.start_at<?'];$params=[$begin,$end];
        if($agent!=='all'){$where[]='e.agent_id=?';$params[]=$agent;}
        if($channel==='none')$where[]='c.id IS NULL';
        elseif($channel!=='all'){$where[]='c.id=?';$params[]=$channel;}
        $state="CASE WHEN e.canceled=1 THEN 'canceled' WHEN sr.outcome='ok' AND er.outcome='ok' THEN 'completed'
          WHEN sr.outcome IN ('failed','skipped') THEN 'not_started' WHEN sr.outcome='uncertain' OR er.outcome IN ('failed','skipped','uncertain') THEN 'uncertain'
          WHEN sr.outcome='ok' AND e.stop_at<".($now-300)." THEN 'missing' WHEN sr.outcome='ok' THEN 'running'
          WHEN e.stream_at<".($now-120)." THEN 'missing' ELSE 'waiting' END";
        $select="SELECT e.id,e.title,e.agent_id,e.start_at,e.end_at,e.stream_at,e.stop_at,a.label AS regia,c.title AS channel,c.id AS channel_id,j.broadcast_id,
          sr.outcome AS start_outcome,sr.code AS start_code,sr.observed_at AS actual_start,
          er.outcome AS stop_outcome,er.code AS stop_code,er.observed_at AS actual_stop,
          EXISTS(SELECT 1 FROM sc_override_commands oc WHERE oc.event_id=e.id AND oc.revision=e.revision AND oc.status='accepted') AS remote_override,
          EXISTS(SELECT 1 FROM sc_audit au WHERE au.created_at BETWEEN FROM_UNIXTIME(e.prepare_at-7200) AND FROM_UNIXTIME(GREATEST(e.close_at+86400,COALESCE(sr.observed_at,0),COALESCE(er.observed_at,0))) AND au.action='override.state' AND au.subject=e.id AND au.actor=CONCAT('agent:',e.agent_id)) AS observed_override,
          $state AS report_state".REPORT_EVENT_JOIN.' WHERE '.implode(' AND ',$where);
    }else{
        // Existing operational audit is read-only. Report does not prune those records.
        $from=gmdate('Y-m-d H:i:s',$begin);$to=gmdate('Y-m-d H:i:s',$end);
        $filter=$agent==='all'?'':' AND a.id=?';
        $one=[$from,$to];if($agent!=='all')$one[]=$agent;
        $params=[...$one,...$one,...$one];
        $select="SELECT c.id AS row_id,UNIX_TIMESTAMP(c.created_at) AS when_at,a.label AS regia,'obs' AS kind,c.action,CASE WHEN c.outcome IS NOT NULL THEN c.outcome WHEN c.dispatched_at IS NOT NULL AND c.dispatched_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 120 SECOND) THEN 'missing' WHEN c.dispatched_at IS NOT NULL THEN 'dispatched' WHEN c.expires_at<=UTC_TIMESTAMP() THEN 'expired' ELSE 'pending' END AS result,c.result_code AS code,t.target_name AS target,NULL AS event_title
          FROM sc_obs_commands c JOIN sc_agents a ON a.id=c.agent_id LEFT JOIN sc_obs_command_targets t ON t.command_id=c.id
          WHERE c.created_at>=? AND c.created_at<?$filter
          UNION ALL
          SELECT c.id,UNIX_TIMESTAMP(c.created_at),a.label,'override',c.action,c.status,c.code,NULL,e.title
          FROM sc_override_commands c JOIN sc_agents a ON a.id=c.agent_id JOIN sc_schedule_events e ON e.id=c.event_id
          WHERE c.created_at>=? AND c.created_at<?$filter
          UNION ALL
          SELECT CAST(au.id AS CHAR),UNIX_TIMESTAMP(au.created_at),a.label,'agent','override_state','observed',NULL,NULL,e.title
          FROM sc_audit au JOIN sc_agents a ON au.actor=CONCAT('agent:',a.id) LEFT JOIN sc_schedule_events e ON e.id=au.subject AND e.agent_id=a.id
          WHERE au.created_at>=? AND au.created_at<? AND au.action='override.state'$filter";
        return [$select,$params,'when_at DESC, row_id DESC, kind'];
    }
    if($status!=='all'){$select='SELECT * FROM ('.$select.') report_filtered WHERE report_state=?';$params[]=$status;}
    return [$select,$params,$view==='sessions'?'first_seen DESC,id DESC':'start_at DESC,id DESC'];
}
function reportActionLabel(array $r): string {
    return match($r['kind']){
        'obs'=>OBS_ACTIONS[$r['action']]??'Comando OBS',
        'override'=>OVERRIDE_ACTIONS[$r['action']]??'Comando override',
        default=>'Cambio override dalla regia'
    };
}
function reportActionOutcome(array $r): string {
    if($r['kind']==='obs')return OBS_OUTCOMES[$r['result']]??(['pending'=>'In attesa','dispatched'=>'Inviato','expired'=>'Scaduto senza invio','missing'=>'Esito non ricevuto'][$r['result']]??'Esito non ricevuto');
    return ['accepted'=>'Acquisito','rejected'=>'Rifiutato','expired'=>'Scaduto','queued'=>'In attesa','observed'=>'Rilevato'][$r['result']]??'Da verificare';
}
function reportVideoUrl($id): ?string {return is_string($id)&&preg_match('/^[A-Za-z0-9_-]{11}$/D',$id)?'https://www.youtube.com/watch?v='.$id:null;}
function reportDuration(int $s): string {return sprintf('%d:%02d:%02d',intdiv(max(0,$s),3600),intdiv(max(0,$s)%3600,60),max(0,$s)%60);}
