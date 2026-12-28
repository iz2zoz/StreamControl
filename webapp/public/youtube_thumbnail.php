<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/schedule.php';
require dirname(__DIR__).'/private/youtube.php';
requireAccountsSchema();sessionInit();requireUser();ensureYoutubeSchema();
if($_SERVER['REQUEST_METHOD']!=='GET'||!scheduleId($_GET['id']??null)){http_response_code(404);exit;}
$r=q('SELECT thumb_mime,thumbnail FROM sc_yt_templates WHERE id=?',[$_GET['id']])->fetch();
if(!$r||!in_array($r['thumb_mime'],['image/jpeg','image/png'],true)||!is_string($r['thumbnail'])){http_response_code(404);exit;}
header('Content-Type: '.$r['thumb_mime']);header('Content-Length: '.strlen($r['thumbnail']));echo $r['thumbnail'];
