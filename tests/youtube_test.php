<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/security.php';
require __DIR__.'/../webapp/private/schedule.php';
require __DIR__.'/../webapp/private/youtube.php';
require __DIR__.'/../webapp/private/obs.php';
require __DIR__.'/../webapp/private/youtube_template_catalog.php';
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

$inv=['streams'=>[['id'=>'key_test','title'=>'Key','streamName'=>'secret-stream-key']], 'playlists'=>[['id'=>'pl_test','title'=>'Playlist']]];
$profiles=['profiles'=>['names'=>['My profile'],'observed_at'=>'2026-01-01']];
$catalog=ytModelCatalogData('UC_one',str_repeat('a',32),$inv,$profiles);
ytCheck($catalog['ready']&&$catalog['streams']===[['id'=>'key_test','title'=>'Key']]&&$catalog['profiles']===['My profile'],'catalog projection contains only safe identifiers and labels');
$token=ytModelCatalogToken($catalog);
ytCheck($token===ytModelCatalogToken($catalog)&&$token!==ytModelCatalogToken(array_replace($catalog,['channel'=>'UC_two']))&&$token!==ytModelCatalogToken(array_replace($catalog,['agent'=>str_repeat('b',32)]))&&$token!==ytModelCatalogToken(array_replace($catalog,['profiles'=>['Changed']])),'catalog token bound to both selectors and actual catalog');
ytCheck(!ytModelCatalogData('UC_one',str_repeat('a',32),$inv,[])['ready'],'missing profiles block model creation');

ytCheck(ytChatDefault([])===0&&ytChatDefault(['chat_enabled'=>null])===0&&ytChatDefault(['chat_enabled'=>'1'])===1,'new occurrence defaults to chat off; explicit preference respected');
ytCheck(ytChatWarning(['chat_enabled'=>0])&&!ytChatWarning(['chat_enabled'=>1])&&!ytChatWarning(['chat_enabled'=>null])&&!ytChatWarning(['chat_enabled'=>'0','chat_confirmed_at'=>'2026-01-01 10:00:00']),'chat warning is advisory, legacy unspecified and manual confirmation distinct');
try{ytChatChoice('unexpected');throw new RuntimeException('invalid chat accepted');}catch(DomainException){}
try{ytChatValidate(1,['made_for_kids'=>1]);throw new RuntimeException('kids chat accepted');}catch(DomainException){}
ytChatValidate(0,['made_for_kids'=>1]);ytChatValidate(1,['made_for_kids'=>0]);
$event=['title'=>'Messa','start_at'=>1800000000,'end_at'=>1800003600];
$template=['description'=>'Descrizione','privacy'=>'private','made_for_kids'=>0,'dvr'=>1];
ytCheck(ytBroadcastBody($event,$template+['chat_enabled'=>0])===$body&&ytBroadcastBody($event,$template+['chat_enabled'=>1])===$body,'chat preference never adds unsupported Google API fields');
