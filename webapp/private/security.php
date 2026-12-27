<?php
declare(strict_types=1);

function e(string|int|null $value): string {
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function b32encode(string $bytes): string {
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $out = ''; $acc = 0; $bits = 0;
    foreach (str_split($bytes) as $byte) {
        $acc = ($acc << 8) | ord($byte); $bits += 8;
        while ($bits >= 5) { $bits -= 5; $out .= $alphabet[($acc >> $bits) & 31]; }
        $acc &= (1 << $bits) - 1;
    }
    if ($bits) $out .= $alphabet[($acc << (5 - $bits)) & 31];
    return $out;
}

function b32decode(string $input): string {
    if (!preg_match('/^[A-Z2-7]+$/D', $input)) throw new InvalidArgumentException('Base32 invalida');
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $out = ''; $acc = 0; $bits = 0;
    foreach (str_split($input) as $char) {
        $acc = ($acc << 5) | strpos($alphabet, $char); $bits += 5;
        if ($bits >= 8) { $bits -= 8; $out .= chr(($acc >> $bits) & 255); }
        $acc &= (1 << $bits) - 1;
    }
    if ($acc !== 0 || !hash_equals(b32encode($out), $input)) throw new InvalidArgumentException('Base32 non canonica');
    return $out;
}

function hotp(string $secret, int $counter, int $digits = 6): string {
    if ($counter < 0 || !in_array($digits, [6, 8], true)) throw new InvalidArgumentException('Contatore o cifre non validi');
    $hash = hash_hmac('sha1', pack('N2', intdiv($counter, 4294967296), $counter % 4294967296), b32decode($secret), true);
    $i = ord($hash[19]) & 15;
    $num = unpack('N', substr($hash, $i, 4))[1] & 0x7fffffff;
    return str_pad((string)($num % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
}

function totpMatch(string $secret, string $code, int $now, int $last = -1): ?int {
    if (!preg_match('/^[0-9]{6}$/D', $code)) return null;
    $counter = intdiv($now, 30);
    foreach ([0, -1, 1] as $delta) {
        $candidate = $counter + $delta;
        if ($candidate >= 0 && $candidate > $last && hash_equals(hotp($secret, $candidate), $code)) return $candidate;
    }
    return null;
}

function seal(string $plaintext, string $key): string {
    $iv = random_bytes(12);
    $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'sc:v1:totp', 16);
    if ($cipher === false) throw new RuntimeException('Cifratura non riuscita');
    return base64_encode($iv . $tag . $cipher);
}

function unseal(string $encoded, string $key): string {
    $bytes = base64_decode($encoded, true);
    if ($bytes === false || strlen($bytes) < 29) throw new RuntimeException('Credenziale non valida');
    $plain = openssl_decrypt(substr($bytes, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA,
        substr($bytes, 0, 12), substr($bytes, 12, 16), 'sc:v1:totp');
    if ($plain === false) throw new RuntimeException('Credenziale non decifrabile');
    return $plain;
}

function passwordPolicy(string $p): bool {
    return strlen($p) >= 14 && strlen($p) <= 72 && !str_contains($p, "\0");
}
function makePassword(string $p): string {
    if (!passwordPolicy($p)) throw new InvalidArgumentException('Password: da 14 a 72 byte.');
    return defined('PASSWORD_ARGON2ID')
        ? password_hash($p, PASSWORD_ARGON2ID, ['memory_cost'=>32768, 'time_cost'=>3, 'threads'=>1])
        : password_hash($p, PASSWORD_BCRYPT, ['cost'=>12]);
}
function tokenHash(string $token): string { return hash('sha256', $token); }
function randomToken(int $bytes = 32): string { return bin2hex(random_bytes($bytes)); }

function statusOf(?string $seen, ?string $revoked, int $now): string {
    if ($revoked !== null) return 'revoked';
    if ($seen === null) return 'waiting';
    $t = strtotime($seen . ' UTC');
    if ($t === false) return 'offline';
    $age = max(0, $now - $t);
    return $age <= 75 ? 'online' : ($age <= 180 ? 'stale' : 'offline');
}
