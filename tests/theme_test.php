<?php
declare(strict_types=1);
require __DIR__.'/../webapp/private/theme.php';
function themeCheck(bool $ok,string $label): void {
    if(!$ok)throw new RuntimeException($label);
    echo "PASS: $label\n";
}
$root=sys_get_temp_dir().'/streamcontrol-theme-'.bin2hex(random_bytes(8));
mkdir($root.'/images',0700,true);
try {
    themeCheck(themeBodyClasses(false,$root)==='page-public'&&themeBodyClasses(true,$root)==='page-app'&&themeCustomCss($root)===null,'default pages without local theme assets');
    touch($root.'/images/login-bg.webp');
    touch($root.'/images/dashboard-bg-mobile.webp');
    themeCheck(themeBodyClasses(false,$root)==='page-public has-theme-bg'&&themeBodyClasses(true,$root)==='page-app has-theme-bg-portrait','separate public and authenticated responsive images');
    touch($root.'/images/logo.png');
    touch($root.'/images/login-bg-mobile.webp');
    themeCheck(themeBodyClasses(false,$root)==='page-public has-theme-bg has-theme-bg-portrait has-brand-logo','optional portrait image and logo');
    touch($root.'/custom.css');
    themeCheck(themeCustomCss($root)==='assets/custom.css?v='.(string)filemtime($root.'/custom.css'),'local overrides loaded with cache version');
} finally {
    foreach(glob($root.'/images/*')?:[] as $file)unlink($file);
    if(is_file($root.'/custom.css'))unlink($root.'/custom.css');
    rmdir($root.'/images');rmdir($root);
}
