<?php
declare(strict_types=1);

// All browser writes use the same local lock. Never overwrite an existing
// configuration on an unconfigured endpoint, even during concurrent requests.
function withConfigLock(callable $fn): mixed {
    $old = umask(0077);
    try { $h = fopen(__DIR__ . '/.install.lock','c'); }
    finally { umask($old); }
    if ($h === false) throw new RuntimeException('Directory privata non scrivibile.');
    try {
        if (!flock($h, LOCK_EX)) throw new RuntimeException('Lock di installazione non disponibile.');
        return $fn();
    } finally { flock($h, LOCK_UN); fclose($h); }
}
function writeConfig(array $config, bool $replace = false): void {
    withConfigLock(static fn()=>writeConfigUnderLock($config,$replace));
}
// Caller must already hold withConfigLock().
function writeConfigUnderLock(array $config,bool $replace=false): void {
        $path = __DIR__ . '/config.php';
        clearstatcache(true,$path);
        if (!$replace && file_exists($path)) throw new RuntimeException('Configurazione già esistente.');
        if ($replace && !is_file($path)) throw new RuntimeException('Configurazione non trovata.');
        $tmp = __DIR__ . '/.config-' . randomToken(16) . '.php';
        $old = umask(0077);
        try {
            $data = "<?php\ndeclare(strict_types=1);\nreturn " . var_export($config,true) . ";\n";
            $handle = fopen($tmp,'xb');
            if (!$handle) throw new RuntimeException('Impossibile creare file privato.');
            try {
                if (fwrite($handle,$data) !== strlen($data) || !fflush($handle)) throw new RuntimeException('Scrittura incompleta.');
            } finally { fclose($handle); }
            if (!chmod($tmp,0600)) throw new RuntimeException('Permessi privati non applicabili.');
            if (!rename($tmp,$path)) throw new RuntimeException('Salvataggio configurazione non riuscito.');
            if (function_exists('opcache_invalidate')) @opcache_invalidate($path,true);
        } finally {
            umask($old);
            if (is_file($tmp)) @unlink($tmp);
        }
}
