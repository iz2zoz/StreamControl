<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();
$user=requireUser();
if(!canManageRegies($user)){http_response_code(403);exit('Operazione non autorizzata.');}
if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);exit;}
$pairCode=(string)($_SESSION['pair_code']??'');unset($_SESSION['pair_code']);
$error=(string)($_SESSION['pair_error']??'');unset($_SESSION['pair_error']);
$flash=(string)($_SESSION['flash']??'');unset($_SESSION['flash']);
$pairings = canManageRegies($user) ? q('SELECT id,label,expires_at FROM sc_pairings WHERE expires_at>UTC_TIMESTAMP() AND consumed_at IS NULL AND canceled_at IS NULL ORDER BY id DESC LIMIT 100')->fetchAll() : [];
pageStart('Associa regia',true);
?>
<div class="heading"><div><h1>Associa regia</h1><p>Genera un codice monouso per una postazione Windows.</p></div><a class="button secondary" href="index.php">Torna alle regie</a></div>
<?php notice($error);notice($flash,'success'); ?>
<?php if ($pairCode !== ''): ?>
<div class="panel pairing-result"><h2>Codice di associazione</h2><p>Valido per 10 minuti e utilizzabile una sola volta. Copialo nell’agent Windows; non sarà mostrato nuovamente dopo l'aggiornamento della pagina.</p>
<pre class="secret"><?= e($pairCode) ?></pre>
<p class="muted">Server: <strong><?= e(rtrim($cfg['base_url'],'/')) ?></strong></p></div>
<?php endif; ?>
<section class="panel"><h2>Nuova postazione</h2><form method="post" action="index.php"><?= csrfField() ?><input type="hidden" name="action" value="pair"><label>Nome postazione<input name="label" placeholder="Regia principale" maxlength="100" required></label><button>Genera codice</button></form>
<?php if ($pairings): ?><div class="section-head pending"><h3>Codici in attesa</h3></div><?php foreach($pairings as $p): ?><div class="pending-row"><div><strong><?= e($p['label']) ?></strong><small>Scade <?= e(localDate($p['expires_at'])) ?></small></div><form method="post" action="index.php"><?= csrfField() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= e($p['id']) ?>"><button class="ghost">Annulla</button></form></div><?php endforeach; ?><?php endif; ?>
</section>
<?php pageEnd(); ?>
