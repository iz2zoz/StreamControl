<?php
declare(strict_types=1);
function pageStart(string $title, bool $auth = false): void { ?>
<!doctype html>
<html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?> · StreamControl</title><link rel="stylesheet" href="assets/style.css"></head>
<body>
<header class="topbar"><a href="index.php" class="brand"><span class="brandmark"><span></span></span>Stream<span>Control</span></a>
<?php if ($auth): ?><nav><a href="index.php">Regie</a><a href="index.php?view=audit">Registro</a></nav>
<form method="post" class="logout"><?= csrfField() ?><input type="hidden" name="action" value="logout"><button class="ghost">Esci</button></form>
<?php else: ?><span class="version">0.1.1 · Alpha</span><?php endif; ?></header>
<main class="shell<?= $auth ? '' : ' narrow' ?>">
<?php }
function pageEnd(): void { ?>
</main><footer>StreamControl <span>0.1.1 · IZ2ZOZ</span></footer>
<script src="assets/dashboard.js" defer></script></body></html><?php }
function notice(string $message, string $kind = 'error'): void { if ($message !== ''): ?>
<p class="notice <?= e($kind) ?>" role="status"><?= e($message) ?></p><?php endif; }
