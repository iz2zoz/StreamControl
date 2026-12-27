<?php
declare(strict_types=1);

const SC_ROLES = ['admin'=>'Amministratore','operator'=>'Operatore','viewer'=>'Consultazione'];

// Additive migration from 0.1.0/0.1.1. Never drop tables or change hashes/keys.
// On interrupted migration it resumes under the same advisory lock.
function ensureAccountsSchema(): bool {
    global $db,$cfg;
    $exists = static fn(string $table): bool => (int)q(
        'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?',[$table])->fetchColumn() === 1;
    if (!$exists('sc_users')) return false;
    if ($exists('sc_account_meta') && (int)q('SELECT version FROM sc_account_meta WHERE id=1')->fetchColumn() >= 1) return true;
    $lock='sc_accounts_' . substr(hash('sha256',$cfg['db_name']),0,40);
    if (!(int)q('SELECT GET_LOCK(?,10)',[$lock])->fetchColumn()) throw new RuntimeException('Migrazione occupata.');
    try {
        $columns=q("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='sc_users'")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('role',$columns,true)) $db->exec("ALTER TABLE sc_users ADD COLUMN role VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'viewer'");
        if (!in_array('auth_version',$columns,true)) $db->exec('ALTER TABLE sc_users ADD COLUMN auth_version BIGINT UNSIGNED NOT NULL DEFAULT 1');
        if (!in_array('reset_required',$columns,true)) $db->exec('ALTER TABLE sc_users ADD COLUMN reset_required TINYINT NOT NULL DEFAULT 0');
        foreach (explode(';',(string)file_get_contents(__DIR__.'/accounts_schema.sql')) as $sql)
            if (trim($sql)!=='') $db->exec($sql);
        if ((int)q('SELECT version FROM sc_account_meta WHERE id=1')->fetchColumn()<1) {
            $db->beginTransaction();
            try {
                // In the old release only the first administrator was supported.
                if (!(int)q("SELECT COUNT(*) FROM sc_users WHERE role='admin' AND enabled=1")->fetchColumn()) {
                    $first=q('SELECT id FROM sc_users WHERE enabled=1 ORDER BY id LIMIT 1 FOR UPDATE')->fetchColumn();
                    if ($first!==false) q("UPDATE sc_users SET role='admin' WHERE id=?",[$first]);
                }
                q('INSERT INTO sc_account_meta(id,version) VALUES(1,1) ON DUPLICATE KEY UPDATE version=VALUES(version)');
                $db->commit();
            } catch(Throwable $ex) { if($db->inTransaction())$db->rollBack(); throw $ex; }
        }
        return true;
    } finally { q('SELECT RELEASE_LOCK(?)',[$lock]); }
}
function requireAccountsSchema(): void {
    global $cfg;
    if (!ensureAccountsSchema()) {
        if (!empty($cfg['setup_enabled']) && $_SERVER['REQUEST_METHOD']==='GET') redirect('setup.php');
        http_response_code(503); exit('Schema utenti non inizializzato.');
    }
}
function roleValid(string $role): bool { return isset(SC_ROLES[$role]); }
function isAdmin(?array $user): bool { return ($user['role']??'')==='admin'; }
function canManageRegies(?array $user): bool { return in_array($user['role']??'', ['admin','operator'],true); }
function currentUser(): ?array {
    if (!isset($_SESSION['uid'])) return null;
    $user=q('SELECT id,email,role,auth_version FROM sc_users WHERE id=? AND enabled=1 AND reset_required=0',[$_SESSION['uid']])->fetch();
    if (!$user || !roleValid($user['role']) || (string)$user['auth_version'] !== (string)($_SESSION['auth_version']??'')) {
        $_SESSION=[]; session_regenerate_id(true); $_SESSION['csrf']=randomToken(); return null;
    }
    return $user;
}
function requireUser(): array {
    $user=currentUser();
    if (!$user) redirect('index.php');
    return $user;
}
function requireAdmin(): array {
    $user=requireUser();
    if(!isAdmin($user)){http_response_code(403);exit('Accesso riservato agli amministratori.');}
    return $user;
}
function validEmail(string $email): bool { return strlen($email)<=254 && filter_var($email,FILTER_VALIDATE_EMAIL)!==false; }
function canonicalEmail(string $email): string { return strtolower(trim($email)); }
function accountLock(): void { q('SELECT version FROM sc_account_meta WHERE id=1 FOR UPDATE')->fetchColumn(); }
function lockActor(array $user): array {
    $row=q('SELECT * FROM sc_users WHERE id=? FOR UPDATE',[$user['id']])->fetch();
    if (!$row || !$row['enabled'] || $row['reset_required'] || !roleValid($row['role'])
        || (string)$row['auth_version']!==(string)$user['auth_version']) throw new DomainException('Sessione non più valida. Accedi nuovamente.');
    return $row;
}
// Must be called under a user row lock and inside a transaction. The caller
// commits only after the operation is successful. Recovery code is one-use.
function verifyFactor(array $row,string $password,string $otp): bool {
    global $key;
    if (strlen($password)>72 || str_contains($password,"\0") || !password_verify($password,$row['password_hash'])) return false;
    $matched=totpMatch(unseal($row['totp_secret'],$key),trim($otp),time(),(int)$row['last_totp']);
    if ($matched!==null) {
        q('UPDATE sc_users SET last_totp=? WHERE id=?',[$matched,$row['id']]); return true;
    }
    $normalized=strtolower(str_replace('-','',trim($otp)));
    return preg_match('/^[0-9a-f]{32}$/D',$normalized)===1 &&
        q('UPDATE sc_recovery SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND code_hash=? AND used_at IS NULL',[$row['id'],tokenHash($normalized)])->rowCount()===1;
}
function newRecoveryCodes($uid): array {
    q('DELETE FROM sc_recovery WHERE user_id=?',[$uid]); $out=[];
    for($i=0;$i<10;$i++){
        $code=randomToken(16);$out[]=implode('-',str_split($code,8));
        q('INSERT INTO sc_recovery(user_id,code_hash) VALUES(?,?)',[$uid,tokenHash($code)]);
    }
    return $out;
}
function cancelActorPairings($uid): void {
    q('UPDATE sc_pairings SET canceled_at=UTC_TIMESTAMP() WHERE created_by=? AND consumed_at IS NULL AND canceled_at IS NULL',[$uid]);
}
function revokeUserTokens(string $email): void {
    q('UPDATE sc_user_tokens SET canceled_at=UTC_TIMESTAMP() WHERE email=? AND used_at IS NULL AND canceled_at IS NULL',[$email]);
}
// In transaction after accountLock. Reset immediately invalidates all sessions
// and prevents use of the old credentials. An administrator may re-issue it.
function issueUserToken(string $purpose,string $email,string $role,?string $uid,?string $actor): string {
    revokeUserTokens($email);
    $token=randomToken();
    $hours=$purpose==='invite'?24:1;
    q('INSERT INTO sc_user_tokens(token_hash,purpose,email,role,user_id,created_by,created_at,expires_at) VALUES(?,?,?,?,?,?,UTC_TIMESTAMP(),DATE_ADD(UTC_TIMESTAMP(),INTERVAL '.$hours.' HOUR))',
        [tokenHash($token),$purpose,$email,$role,$uid,$actor]);
    if ($purpose==='reset') {
        q('UPDATE sc_users SET reset_required=1,auth_version=auth_version+1 WHERE id=?',[$uid]);
        cancelActorPairings($uid);
    }
    return $token;
}
function newSessionVersion(array $row): void {
    $new=(int)$row['auth_version']+1;
    session_regenerate_id(true);
    $_SESSION=['uid'=>$row['id'],'auth_version'=>(string)$new,'login'=>time(),'seen'=>time(),'csrf'=>randomToken()];
}
function reauthFields(): void { ?>
<label>Password attuale<input type="password" name="current_password" required maxlength="72" autocomplete="current-password"></label>
<label>Nuovo codice TOTP o codice di recupero<input name="current_otp" required maxlength="40" autocomplete="one-time-code"></label>
<?php }
