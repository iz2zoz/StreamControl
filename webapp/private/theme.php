<?php
declare(strict_types=1);

// Fixed deploy-time assets only. No user uploads or database settings.
function themeBodyClasses(bool $auth,string $assets=__DIR__.'/../public/assets'): string {
    $prefix=$auth?'dashboard':'login';
    $classes=[$auth?'page-app':'page-public'];
    if(is_file($assets.'/images/'.$prefix.'-bg.webp'))$classes[]='has-theme-bg';
    if(is_file($assets.'/images/'.$prefix.'-bg-mobile.webp'))$classes[]='has-theme-bg-portrait';
    if(is_file($assets.'/images/logo.png'))$classes[]='has-brand-logo';
    return implode(' ',$classes);
}
function themeCustomCss(string $assets=__DIR__.'/../public/assets'): ?string {
    $file=$assets.'/custom.css';
    return is_file($file)?'assets/custom.css?v='.(string)filemtime($file):null;
}
