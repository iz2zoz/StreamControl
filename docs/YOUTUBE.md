# YouTube Live Manager indipendente da WordPress

## Configurazione Google Cloud

La scheda **Setup sistema → Guida Google Cloud** contiene i passaggi
completi e l’URI OAuth specifico dell’installazione.

- Crea o riusa un progetto Google Cloud con YouTube Data API v3 abilitata.
- Configura l'app OAuth (schermata consenso, audience, tester se necessario).
- Crea un client OAuth **Web application**, non Desktop. Copia esattamente il
  redirect URI mostrato in StreamControl → Setup sistema → Associa YouTube (termina in
  `/youtube_callback.php`). Deve essere HTTPS, con il percorso reale della
  webapp. Inseriscilo negli URI di reindirizzamento autorizzati.
- Inserisci Client ID e Client secret nella scheda Associa YouTube (solo amministratori).
- Premi Collega / riautorizza un canale, scegli l'account/canale corretto
  su Google e quindi premi **Completa collegamento** sulla pagina di ritorno.
  Usa lo stesso browser/sessione StreamControl. Il passaggio esplicito mantiene
  il cookie di sessione SameSite=Strict; non serve indebolire la MFA.
- Il client richiede lo scope `youtube.force-ssl`, consenso offline e PKCE.
  Refresh token e secret sono cifrati con AES-GCM e una chiave derivata
  dall'app key; non vengono visualizzati in dashboard o inviati all'agent.
- Una singola applicazione OAuth può collegare più canali: ripeti il
  collegamento per ciascuno. Riautorizza il medesimo canale se il refresh token
  non è più valido. Google può limitare durata e disponibilità del token per
  app esterne in modalità Testing: verifica in Google Cloud la configurazione
  adatta all'uso continuativo e gli eventuali requisiti di verifica.
  Disconnessione/revoca si gestisce da Google; una funzione di rimozione in
  StreamControl con migrazione degli eventi è prevista in una release futura.

Documentazione ufficiale:
- https://developers.google.com/identity/protocols/oauth2/web-server
- https://developers.google.com/youtube/data/live/broadcasts-and-streams
- https://developers.google.com/youtube/data/reference/rest/v3/liveBroadcasts/insert
- https://developers.google.com/youtube/data/reference/rest/v3/liveBroadcasts/bind

## Canali, profili e modelli

1. Sincronizza **chiavi e playlist**: l'app legge gli ID e i nomi delle chiavi
   riutilizzabili e lo stato/health, non il valore segreto della stream key.
2. Crea un profilo OBS con la chiave _esatta_ già configurata da YouTube Studio.
   Apri OBS per sincronizzare il catalogo con il server.
3. YouTube → Nuovo modello diretta: seleziona canale e regia: chiavi, playlist e profili si caricano automaticamente.
   Durante il caricamento le scelte dipendenti e il salvataggio sono bloccati.
   Le selezioni e la conferma di mappatura vengono azzerate a ogni cambio;
   gli altri campi del modulo, compresa la miniatura, restano intatti.
   Ricarica cataloghi legge gli inventari locali senza richiedere nuove chiamate Google.
   Scegli la chiave per nome e il profilo corrispondente; conferma la mappatura.
   Imposta titolo predefinito, descrizione, visibilità (privata per la prova),
   dichiarazione destinato ai bambini, playlist, DVR e miniatura JPG/PNG
   (limite applicativo 2 MiB). La miniatura è conservata nel DB e visibile
   solo in sessione autenticata.
4. Il modello è una configurazione immutabile riutilizzabile. Crea un nuovo
   modello per modificare i default e archivia il vecchio: i job già associati
   non cambiano. Il titolo e gli orari delle singole occorrenze sono modificabili
   dal palinsesto; non si cambia canale/chiave/modello di una diretta già associata.
5. Dal palinsesto seleziona la regia e il modello. Il campo titolo viene
   precompilato se vuoto, il profilo viene selezionato. Completa raccolta
   scene, orari, offset e ricorrenza. È anche possibile aggiungere un modello
   a un evento OBS già programmato purché ancora modificabile.
6. Conserva Advanced Scene Switcher per sigla, sorgente, sigla finale e tappo.
   Per questa integrazione auto start/stop sono obbligatori: YouTube può
   iniziare a pubblicare appena riceve il segnale dell'encoder e terminare
   dopo un ritardo quando non lo riceve più. Non è lo scheduledStartTime a
   comandare l'avvio. Gli offset OBS servono a includere le sigle.

## Worker: esecuzione indipendente dal browser

La dashboard ha il pulsante **Esegui ora (1 evento)**, utile per il collaudo.
Per la creazione e associazione tempestiva delle dirette, raccomandiamo un cron reale ogni 1–10 minuti. Se il pannello Aruba impone un minimo di 30 minuti, configura il cron HTTPS esterno per passaggi più frequenti e imposta l’intervallo atteso effettivo nel centro allarmi. L'effettiva disponibilità
del cron CLI dipende dal piano di hosting; verifica nel tuo pannello Aruba.

Se hai un cron PHP CLI, indica il file (sostituisci il percorso assoluto):
```sh
php /percorso/SC/public/youtube_worker.php
```

Altrimenti, su un server affidabile (es. un LXC Proxmox sempre acceso) usa
un cron esterno HTTPS. In Setup sistema → Cron genera la chiave cron, copiala una sola
volta e custodiscila in una configurazione leggibile solo dal relativo utente
di sistema. Un esempio di script privato, con la chiave letta da un file
protetto da permessi 600:
```sh
#!/bin/sh
set -eu
KEY="$(cat /percorso/privato/sc-cron.key)"
printf 'header = "X-StreamControl-Cron: %s"\n' "$KEY" | \
  curl --config - --silent --show-error --fail --max-time 120 \
  -X POST \
  "https://tuo-dominio.example/SC/public/youtube_worker.php"
```
Non mettere la chiave nell'URL, in GitHub o in un log. Evita servizi di cron
pubblici non fidati. Rigenerandola invalidi la precedente. Il worker usa un
lock MySQL per impedire elaborazioni concorrenti, e crea/prepara una diretta
per invocazione (o elabora un replay/controllo di stato se la coda è vuota).
Controlla sulla pagina YouTube l'ultimo passaggio.

### Ciclo di vita

- Gli eventi ricorrenti sono materializzati fino a 180 giorni nel palinsesto.
  Il worker crea i broadcast ricorrenti nell'orizzonte di 14 giorni; quelli
  più lontani restano in attesa. Gli **eventi singoli** si possono programmare
  entro 366 giorni e il worker li crea sin dal prossimo passaggio, anche se
  molto lontani. Dal palinsesto, dopo il salvataggio, premi **Crea / aggiorna
  link ora** per elaborare esattamente quell'evento senza attendere il cron.
  Quando titolo, descrizione, miniatura e playlist sono pronti, puoi copiare
  l'URL YouTube; la modalità privata non lo rende accessibile a tutti.
  Verifica il link in Studio e, con visibilità pubblica/non in elenco,
  in una finestra anonima prima di diffonderlo.
  La chiave viene associata al massimo un'ora prima della preparazione OBS,
  indipendentemente da quando il broadcast è stato creato.
- Per evitare avvii errati con stream riutilizzabili, il worker controlla
  che nessun altro broadcast attivo/futuro (anche creato in Studio) abbia
  la stessa associazione e che l'ingest non sia attivo; limita le letture
  e si ferma se non può completare la verifica. Se la chiave è occupata,
  riprova dopo almeno un minuto. Non scollega né cancella eventi di altri
  sistemi. Se l'evento entra nella finestra di 5 minuti senza autorizzazione
  va in errore; intervenire manualmente.
- Gli eventi in coda, in attesa o in errore restano visibili nel palinsesto
  centralizzato e nell'agent 0.4 senza essere eseguiti. Solo dopo l'associazione
  e la verifica dello status ready, auto start/stop e stream ID il server
  incrementa la revisione e inserisce l'evento nel piano eseguibile.
- Il palinsesto locale è cache con lease: annullamenti/modifiche del server
  richiedono conferma di sync. Un agent offline può conservare un'autorizzazione
  precedente. **Non modificare/annullare eventi armati con agent offline senza
  intervenire anche sulla macchina**. Non avviare manualmente altri stream
  usando un profilo/chiave riservato da una diretta armata; StreamControl non
  può impedire azioni in OBS/YouTube Studio o su encoder terzi.
- Se il worker riceve un esito ambiguo della creazione, non crea nuovamente
  automaticamente. Amministratore: controlla YouTube Studio; associa l'ID del
  video corrispondente oppure autorizza una nuova creazione dopo aver verificato
  che non esiste. Per annullamento locale già effettuato, questa riconciliazione
  chiude o mette in coda la cancellazione del broadcast ritrovato.
- Si possono modificare titolo e orari dal palinsesto, cancellare un'occorrenza
  o le successive. La cancellazione su YouTube riguarda unicamente i broadcast
  gestiti con ID noto, ancora created/ready; non elimina live o replay.
  I risultati della sincronizzazione restano nella coda.
- Se una diretta precedente non è partita / non si è conclusa ed è ancora
  associata, libera la chiave in Studio dopo verifica. Non forzare l'avvio
  successivo. Lo stato/health sono osservazioni API non telemetria in tempo reale.
  Il worker aggiorna lo stato dei broadcast vicini/recenti quando la coda lo
  consente; il comando Dirette attive/future consente una lettura esplicita.
- Per un modello che richiede replay non in elenco il worker, quando la coda
  lo consente, controlla il completamento ed esegue videos.update. Anche
  una diretta privata diventerà non in elenco se hai scelto tale opzione.
  La verifica è limitata ai sette giorni dopo la fine.
- Le quote YouTube sono finite e dipendono dal progetto: controlla i consumi
  nella console. Il worker evita import di massa, usa paginazione limitata e
  non ripete automaticamente chiamate fallite con esito ambiguo.

## Collaudo

1. Aggiorna webapp, database e agent come da guida. Verifica che il vecchio
   palinsesto OBS e le credenziali continuino a funzionare.
2. Collega un canale di prova. Sincronizza le chiavi e verifica che nessuna
   stream key sia visualizzata. Associa il profilo OBS test.
3. Crea modello privato con descrizione, miniatura, playlist e DVR.
4. Programma due eventi non sovrapposti, il primo con preparazione tra 15
   e 45 minuti. Esegui il worker. Verifica titolo, data, visibilità, auto
   start/stop, miniatura, playlist e stream ID in YouTube Studio. Per il
   secondo oltre un'ora, il broadcast deve essere in attesa di associazione.
5. Verifica che la presenza di un'altra diretta associata alla chiave
   impedisca il bind; non forzare la rimozione in produzione.
6. Verifica il palinsesto locale (in attesa non può eseguire), abilita AUTO
   e osserva le quattro fasi. Conferma l'effettivo start/stop YouTube,
   non soltanto l'esito OBS.
7. Programma, modifica e annulla una diretta privata futura; verifica
   sincronizzazione, ID invariato e cancellazione solo del video previsto.
8. Testa la riconnessione, l'agent offline, il cron, un token scaduto, il
   mancato avvio e la riconciliazione manuale in condizioni controllate.

## Limiti della release alpha

L'API viene utilizzata direttamente da PHP cURL senza Composer/WordPress. Non
crea o rigenera stream key, non cambia le chiavi mentre live e non importa
automaticamente le dirette esterne nel palinsesto: le elenca per consultazione.
I comandi manuali testing/go live/complete, editing avanzato dei metadati
delle dirette esistenti e gestione completa della libreria miniature saranno
valutati dopo il collaudo. La regia live 0.5.0 consente switching basilare delle scene OBS, separato dalle operazioni YouTube.
