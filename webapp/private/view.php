<?php
declare(strict_types=1);
require_once __DIR__.'/theme.php';
function pageStart(string $title, bool $auth = false): void { global $user; ?>
<!doctype html>
<html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · StreamControl</title><link rel="stylesheet" href="assets/style.css?v=0.12.1">
<link rel="stylesheet" href="assets/theme.css?v=0.12.1"><?php if($custom=themeCustomCss()): ?><link rel="stylesheet" href="<?= e($custom) ?>"><?php endif; ?></head>
<body class="<?= e(themeBodyClasses($auth)) ?>">
<header class="topbar"><a href="index.php" class="brand"><span class="brandmark"><span></span></span>Stream<span>Control</span></a>
<?php if ($auth): ?><nav><a href="index.php">Regie</a><a href="palinsesto.php">Palinsesto</a><a href="youtube.php">YouTube</a><a href="multiview.php">Multiview</a><a href="switcher.php">Regia live</a><a href="alerts.php">Allarmi</a><a href="reports.php">Storico</a><?php if (in_array($user['role']??'',['admin','operator'],true)): ?><a href="system_setup.php">Setup sistema</a><?php endif; ?><?php if (($user['role'] ?? '')==='admin'): ?><a href="updates.php">Aggiornamenti</a><a href="backup.php">Backup</a><a href="index.php?view=audit">Registro</a><a href="users.php">Utenti</a><?php endif; ?><a href="account.php">Il mio account</a></nav>
<form method="post" action="index.php" class="logout"><?= csrfField() ?><input type="hidden" name="action" value="logout"><button class="ghost">Esci</button></form>
<?php else: ?><span class="version">0.12.1 · Alpha</span><?php endif; ?></header>
<main class="shell<?= $auth ? '' : ' narrow' ?>">
<?php }
function pageEnd(): void { ?>
</main><footer>StreamControl <span>0.12.1 · IZ2ZOZ</span></footer>
<script src="assets/dashboard.js?v=0.12.1" defer></script></body></html><?php }
function notice(string $message, string $kind = 'error'): void { if ($message !== ''): ?>
<p class="notice <?= e($kind) ?>" role="status"><?= e($message) ?></p><?php endif; }
