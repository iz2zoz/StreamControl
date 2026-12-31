<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/security.php';
require __DIR__.'/../webapp/private/navigation.php';
function csrfField(): string {return '<input type="hidden" name="csrf" value="'.str_repeat('a',64).'">';}
function navCheck(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS: $label\n";
}
function navHtml(string $role,array $page,?int $count): string {
    ob_start();renderNavigation(['role'=>$role],$page,$count);return (string)ob_get_clean();
}
if(($argv[1]??'')==='--fixture'){
    // Browser fixture uses the actual production renderer if PHP is installed.
    echo navHtml($argv[2]??'admin',navPage($argv[3]??'palinsesto.php',$argv[4]??null),2);
    exit;
}
$admin=navGroups('admin');$operator=navGroups('operator');$viewer=navGroups('viewer');
navCheck(array_keys($admin)===['programmazione','live','monitoraggio','setup'],'four navigation groups for admin');
navCheck(array_column($admin['setup']['items'],'label')===['Setup sistema','Aggiornamenti','Backup','Registro','Utenti'],'exact setup grouping');
navCheck(array_column($operator['setup']['items'],'label')===['Setup sistema']&&!isset($viewer['setup']),'role filtering preserves authorization policy');
navCheck(navPage('/SC/public/index.php','audit')===['audit','page']&&navPage('/index.php','audit-invalid')===['regie','page'],'dashboard versus audit active route');
navCheck(navPage('/obs.php')===['regie','location']&&navPage('/override.php')===['palinsesto','location']&&navPage('/alerts_setup.php')===['system_setup','location'],'secondary page parent highlight');
navCheck(navPage('/index.php',['audit'])===['regie','page'],'malformed view is harmless');
$html=navHtml('admin',['audit','page'],7);
navCheck(str_contains($html,'data-nav-group="setup"')&&str_contains($html,'class="nav-group is-current" data-nav-group="setup"')&&str_contains($html,'href="index.php?view=audit" aria-current="page"'),'current group and page markup');
navCheck(substr_count($html,'aria-current=')===1,'only one active primary link');
navCheck(str_contains($html,'name="action" value="logout"')&&str_contains($html,'name="csrf"')&&str_contains($html,'method="post" action="index.php"'),'logout remains CSRF-protected POST');
navCheck(substr_count($html,'data-alert-count')===2&&substr_count($html,'7 allarmi attivi')===4,'alert badge in menu and mobile toggle');
$readOnly=navHtml('viewer',['alerts','page'],0);
navCheck(!str_contains($readOnly,'data-nav-group="setup"')&&!str_contains($readOnly,'href="users.php"')&&!str_contains($readOnly,'href="backup.php"')&&str_contains($readOnly,'href="account.php"'),'viewer sees no privileged links');
navCheck(substr_count($readOnly,' hidden>')===2,'zero badge hidden');
navCheck(str_contains(navHtml('admin',['regie','page'],null),'is-unavailable'),'unknown status not falsely displayed as zero');
navCheck(str_contains(navHtml('admin',['regie','page'],100),'99+'),'large count is bounded visually');
