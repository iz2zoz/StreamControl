<?php
declare(strict_types=1);
require __DIR__ . '/../webapp/private/security.php';
function check(bool $passed,string $name): void {
    if (!$passed) { fwrite(STDERR,"FAIL: $name\n"); exit(1); }
    echo "PASS: $name\n";
}
$secret = b32encode('12345678901234567890');
check($secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ','base32 encoding');
check(b32decode($secret) === '12345678901234567890','base32 decoding');
foreach ([59=>'94287082',1111111109=>'07081804',1111111111=>'14050471',1234567890=>'89005924',2000000000=>'69279037',20000000000=>'65353130'] as $timestamp=>$expected)
    check(hotp($secret,intdiv($timestamp,30),8)===$expected,"RFC 6238 SHA1 at $timestamp");
for ($i=1;$i<=64;$i++) { $random=random_bytes($i); check(b32decode(b32encode($random))===$random,"base32 round-trip $i"); }
$counter=100; $code=hotp($secret,$counter);
check(totpMatch($secret,$code,$counter*30)===$counter,'accept current TOTP');
check(totpMatch($secret,$code,($counter+1)*30)===$counter,'one past time-step');
check(totpMatch($secret,$code,$counter*30,$counter)===null,'reject TOTP replay');
check(totpMatch($secret,'abcxyz',$counter*30)===null,'invalid TOTP format');
$key=random_bytes(32); $sealed=seal($secret,$key);
check(unseal($sealed,$key)===$secret,'AES-GCM round-trip');
try { unseal($sealed,random_bytes(32)); check(false,'reject wrong encryption key'); } catch (RuntimeException) { check(true,'reject wrong encryption key'); }
$bytes=base64_decode($sealed,true); $bytes[30]=chr(ord($bytes[30])^1);
try { unseal(base64_encode($bytes),$key); check(false,'reject tampered ciphertext'); } catch (RuntimeException) { check(true,'reject tampered ciphertext'); }
check(!passwordPolicy('short') && !passwordPolicy(str_repeat('x',73)) && passwordPolicy(str_repeat('x',14)),'password policy');
$p='A sufficiently long password!'; check(password_verify($p,makePassword($p)),'password hashing');
$now=1700000000;
check(statusOf(gmdate('Y-m-d H:i:s',$now-75),null,$now)==='online','online boundary');
check(statusOf(gmdate('Y-m-d H:i:s',$now-76),null,$now)==='stale','stale boundary');
check(statusOf(gmdate('Y-m-d H:i:s',$now-181),null,$now)==='offline','offline boundary');
check(statusOf(null,'2026-01-01 10:00:00',$now)==='revoked','revocation precedes age');
check(statusOf(null,null,$now)==='waiting','waiting');
check(e('<script>')==='&lt;script&gt;','HTML encoding');
