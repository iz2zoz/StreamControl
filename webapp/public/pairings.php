<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
requireAccountsSchema();sessionInit();$user=requireUser();
if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
redirect('system_setup.php?tab=regie');
