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
