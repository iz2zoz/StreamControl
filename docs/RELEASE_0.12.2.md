# StreamControl 0.12.2 alpha — Menu e navigazione responsive

Solo webapp. L'agent rimane alla versione 0.12.1, compreso il suo installer e
la release firmata. Nessuna nuova tabella, configurazione, migrazione o cron.
Il formato del backup resta 0.12.1, compatibile in entrambe le direzioni.

## Aggiornamento

Sovrascrivi i file del pacchetto webapp nella stessa directory di installazione.
Conserva `private/config.php`, `public/assets/custom.css` e le immagini
personalizzate in `public/assets/images/`. Non avviare il workflow di
pubblicazione firmata Windows per questa release: la versione agent è invariata.

## Interfaccia

- **Regie**: accesso diretto alla dashboard.
- **Programmazione**: Palinsesto e YouTube.
- **Controllo live**: Multiview e Regia live.
- **Monitoraggio**: Allarmi e Storico.
- **Setup**: Setup sistema, Aggiornamenti, Backup, Registro e Utenti
  (le ultime quattro voci sono esclusivamente per gli amministratori).
- **Account**: Il mio account ed Esci, con POST protetto da CSRF come prima.

Su schermi fino a 1100 px il menu viene raccolto dietro un pulsante hamburger;
l'account rimane raggiungibile nella barra superiore. Il gruppo della pagina
corrente è evidenziato anche per le sottopagine, e si apre quando si espande
il menu mobile. I sottomenu si aprono al click, tocco o tastiera, si chiudono
con Esc o cliccando fuori; se JavaScript non è disponibile rimangono
accessibili tramite le sezioni HTML native.

Il contatore degli allarmi esclude gli incidenti chiusi e quelli risolti
manualmente. È aggiornato al caricamento della pagina e ogni 30 secondi
quando la pagina è visibile, tramite una richiesta autenticata di sola lettura
che non rinnova il timeout di inattività. Zero allarmi: niente contatore.
Dato non disponibile: indicatore ?. Il dato è quello del monitoraggio
centrale, non una nuova scansione; il cron resta invariato. Il menu aperto
sospende il refresh integrale di dashboard e dettaglio OBS per evitare che
si chiuda mentre l'operatore sta scegliendo una voce.

## Collaudo

Provare su desktop e smartphone/tablet: aprire i quattro gruppi, verificare
il menu account e l'evidenziazione della pagina, la visualizzazione corretta
secondo il ruolo, il contatore e il logout. Nessuna modifica dell'API agent
o degli automatismi OBS/YouTube.

Test automatici: `php tests/navigation_test.php` e
`node tests/navigation_js_test.js` in CI insieme ai test precedenti.
Collaudo browser opzionale con Playwright e Chromium:
`node tests/navigation_ui_test.js` (non necessario per produrre il pacchetto).
