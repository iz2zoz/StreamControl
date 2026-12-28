<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/security.php';
require __DIR__.'/../webapp/private/schedule.php';
require __DIR__.'/../webapp/private/youtube.php';
function ytCheck(bool $ok,string $label): void {if(!$ok)throw new RuntimeException($label);echo "PASS: $label\n";}
$key=random_bytes(32);$cfg=['base_url'=>'https://example.invalid/SC/public'];
$secret=ytSeal('fixture');ytCheck(ytUnseal($secret)==='fixture'&&$secret!=='fixture','OAuth credential encrypted');
try{unseal($secret,$key);throw new RuntimeException('cross-purpose accepted');}catch(RuntimeException $e){if($e->getMessage()==='cross-purpose accepted')throw $e;}
$url=ytOAuthUrl(['client_id'=>'test.apps.googleusercontent.com'],str_repeat('a',64),str_repeat('b',64));
parse_str((string)parse_url($url,PHP_URL_QUERY),$args);
ytCheck($args['state']===str_repeat('a',64)&&$args['access_type']==='offline'&&$args['code_challenge_method']==='S256'&&$args['redirect_uri']==='https://example.invalid/SC/public/youtube_callback.php','OAuth state, offline, PKCE, fixed redirect');
$body=ytBroadcastBody(['title'=>'Messa','start_at'=>1800000000,'end_at'=>1800003600],['description'=>'Descrizione','privacy'=>'private','made_for_kids'=>0,'dvr'=>1]);
ytCheck($body['status']['privacyStatus']==='private'&&$body['status']['selfDeclaredMadeForKids']===false&&$body['contentDetails']['enableAutoStart']&&$body['contentDetails']['enableAutoStop']&&strtotime($body['snippet']['scheduledStartTime'])===1800000000,'private broadcast, explicit audience and UTC schedule');
try{ytText(str_repeat('a',101),100,'Titolo');throw new RuntimeException('long title accepted');}catch(DomainException){}
ytCheck(ytId('UC_test-123',64)&&!ytId('x/../../a',64),'resource ID validation');
