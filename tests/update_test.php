<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/updates.php';
function confirmTest(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
function rejectUpdate(callable $fn,string $label): void {try{$fn();}catch(DomainException){echo "PASS: $label\n";return;}throw new RuntimeException($label);}
$key=openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>3072]);
if(!$key)throw new RuntimeException('RSA generation failed');
$pem=openssl_pkey_get_details($key)['key'];
$manifest=['schema'=>1,'repository'=>UPDATE_REPO,'version'=>'0.10.1','url'=>'https://github.com/'.UPDATE_REPO.'/releases/download/v0.10.1/StreamControl-Agent-0.10.1-win-x64-setup.exe','sha256'=>str_repeat('a',64),'size'=>100000];
$sign=static function(array $m)use($key): array {$raw=json_encode($m,JSON_THROW_ON_ERROR);if(!openssl_sign($raw,$sig,$key,OPENSSL_ALGO_SHA256))throw new RuntimeException('sign');return ['payload'=>base64_encode($raw),'signature'=>base64_encode($sig)];};
$env=$sign($manifest);$m=updManifest($env,$pem);
confirmTest($m['version']==='0.10.1'&&updHex(updKey($pem)['fingerprint'],64),'signature and public key');
rejectUpdate(fn()=>updManifest(array_replace($env,['payload'=>base64_encode('{}')]),$pem),'tampered payload');
rejectUpdate(fn()=>updManifest($sign(array_replace($manifest,['url'=>'https://example.com/setup.exe'])),$pem),'foreign URL');
rejectUpdate(fn()=>updManifest($sign(array_replace($manifest,['repository'=>'other/repo'])),$pem),'foreign repository');
rejectUpdate(fn()=>updKey('-----BEGIN PRIVATE KEY-----'),'private key rejected');
confirmTest(updNewer('0.10.0','0.9.9')&&!updNewer('0.9.9','0.10.0')&&!updNewer('0.10.0','0.10.0'),'strict version increase');
confirmTest(updTrustedUrl('https://release-assets.githubusercontent.com/a')&&!updTrustedUrl('https://github.com.example.com/a')&&!updTrustedUrl('http://github.com/a'),'HTTPS download allowlist');
