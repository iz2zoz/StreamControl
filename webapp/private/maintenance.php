<?php
declare(strict_types=1);
const AUDIT_RETENTIONS=[30,90,180,365,0];
function ensureMaintenanceSchema(): void {
    global $db;
    if(!(int)q("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='sc_maintenance_settings'")->fetchColumn())
        $db->exec((string)file_get_contents(__DIR__.'/maintenance_schema.sql'));
    q('INSERT IGNORE INTO sc_maintenance_settings(id) VALUES(1)');
}
function maintenanceSettings(): array {
    return q('SELECT * FROM sc_maintenance_settings WHERE id=1')->fetch();
}
function maintenanceRetention(int $days): void {
    if(!in_array($days,AUDIT_RETENTIONS,true))throw new DomainException('Conservazione non valida.');
    q('UPDATE sc_maintenance_settings SET audit_days=? WHERE id=1',[$days]);
}
// Cron does one bounded batch; a manual request can repeat batches, never
// touches commands, reports, scheduler ownership or active incident data.
function auditCleanup(int $now,?int $manualDays=null,?string $actor=null): int {
    global $db;
    $db->beginTransaction();
    try{
        $settings=q('SELECT * FROM sc_maintenance_settings WHERE id=1 FOR UPDATE')->fetch();
        $days=$manualDays??(int)$settings['audit_days'];
        if(!in_array($days,AUDIT_RETENTIONS,true))throw new DomainException('Conservazione non valida.');
        $n=0;
        if($manualDays!==null||$days>0){
            $cutoff=$days===0?$now+1:$now-$days*86400;
            $n=q('DELETE FROM sc_audit WHERE created_at<FROM_UNIXTIME(?) ORDER BY id LIMIT 1000',[$cutoff])->rowCount();
            q('UPDATE sc_maintenance_settings SET last_cleanup=? WHERE id=1',[$now]);
        }
        if($actor!==null&&$manualDays!==null)audit($actor,'audit.cleanup',(string)$n);
        $db->commit();return $n;
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
}
