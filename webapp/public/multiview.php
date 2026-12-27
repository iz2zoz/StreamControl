<?php
declare(strict_types=1);
require dirname(__DIR__).'/private/bootstrap.php';
require dirname(__DIR__).'/private/accounts.php';
require dirname(__DIR__).'/private/obs.php';
require dirname(__DIR__).'/private/view.php';
requireAccountsSchema();sessionInit();
$user=requireUser();ensureObsSchema();
pageStart('Multiview',true);
?>
<div class="heading"><div><h1>Multiview</h1><p>Program e Preview delle regie · JPEG, aggiornamento ogni 4 secondi</p></div><a class="button secondary" href="index.php">Torna alle regie</a></div>
<div class="mv-toolbar"><span id="mv-status" class="muted" role="status">Connessione in corso…</span></div>
<div id="mv-wall" class="mv-wall" data-csrf="<?= e($_SESSION['csrf']) ?>"></div>
<p class="hint">Abilita la condivisione delle miniature nella scheda Setup dell’agent. La Preview è disponibile in Studio Mode. Le immagini rappresentano le scene OBS, non il segnale effettivamente ricevuto da YouTube.</p>
<noscript><p>Abilita JavaScript per aggiornare le miniature.</p></noscript>
<script src="assets/multiview.js" defer></script>
<?php pageEnd(); ?>
