<?php
declare(strict_types=1);
require_once __DIR__.'/theme.php';
require_once __DIR__.'/navigation.php';
function pageStart(string $title, bool $auth = false): void { global $user; ?>
<!doctype html>
<html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · StreamControl</title><link rel="stylesheet" href="assets/style.css?v=0.12.3">
<link rel="stylesheet" href="assets/theme.css?v=0.12.3"><link rel="stylesheet" href="assets/navigation.css?v=0.12.3"><?php if($custom=themeCustomCss()): ?><link rel="stylesheet" href="<?= e($custom) ?>"><?php endif; ?></head>
<body class="<?= e(themeBodyClasses($auth)) ?>">
<header class="topbar<?= $auth?' app-topbar':'' ?>"><a href="index.php" class="brand"><span class="brandmark"><span></span></span>Stream<span>Control</span></a>
<?php if($auth): renderNavigation($user,navPage((string)($_SERVER['SCRIPT_NAME']??'index.php'),$_GET['view']??null),navAlertCount());
else: ?><span class="version">0.12.3 · Alpha</span><?php endif; ?></header>
<main class="shell<?= $auth ? '' : ' narrow' ?>">
<?php }
function pageEnd(): void { ?>
</main><footer>StreamControl <span>0.12.3 · IZ2ZOZ</span></footer>
<script src="assets/navigation.js?v=0.12.3" defer></script>
<script src="assets/dashboard.js?v=0.12.3" defer></script></body></html><?php }
function notice(string $message, string $kind = 'error'): void { if ($message !== ''): ?>
<p class="notice <?= e($kind) ?>" role="status"><?= e($message) ?></p><?php endif; }
