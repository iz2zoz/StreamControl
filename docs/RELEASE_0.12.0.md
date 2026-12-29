# StreamControl 0.12.0 alpha — Backup e ripristino

## Aggiornamento normale dalla 0.11.0

1. Prima di aggiornare, copia il database e la cartella privata (in particolare
   `private/config.php`) con gli strumenti dell'hosting. Conserva anche le risorse
   grafiche personalizzate. Proteggi queste copie perché contengono segreti.
2. Sostituisci i file distribuiti della webapp, senza cancellare la configurazione
   privata, le immagini personalizzate o il database. La nuova voce **Backup** è
   disponibile agli amministratori; la migrazione aggiunge una sola tabella.
3. Carica anche le sorgenti su GitHub, inclusa `.github`. Attendi CI verde prima
   di generare la release firmata dell'agent, seguendo la procedura 0.10.2.
   Mantieni la stessa chiave di firma. Non occorre cambiare il cron esistente.
4. Verifica dashboard, storico, palinsesto e connessione agent. Collauda il backup
   senza effettuare un ripristino sul sistema in produzione.

## Backup centrale

Dalla voce Backup, inventa una passphrase lunga, unica (almeno 16 byte, massimo
256) e conservala separatamente dall'archivio. Confermala e inserisci la password
attuale dell'amministratore e un nuovo codice TOTP o di recupero. Scarica
l'archivio `.scbackup`. I dati sono cifrati con AES-256-GCM, derivazione della
chiave PBKDF2-HMAC-SHA256 a 600.000 iterazioni, sale e nonce casuali.
La passphrase non viene memorizzata. Se la perdi, il file non è recuperabile.

Il backup contiene utenti, password hash, segreti MFA/OAuth e Telegram cifrati,
chiave applicativa necessaria a decifrarli, regie, cataloghi, eventi, modelli
YouTube incluse miniature, riferimenti ai broadcast, storico dei risultati,
allarmi e configurazioni, chiave pubblica server di aggiornamento. Non contiene
password del database, token agent/cron riutilizzabili, codici di recupero,
inviti, sessioni, screenshot, coda notifiche o cache operativa. La chiave privata
di firma GitHub rimane separata e non è mai inclusa. Non inviare l'archivio o la
passphrase a terzi.

Verifica archivio: carica il file e inserisci la passphrase. Vengono controllate
autenticità crittografica e struttura, e mostrati i conteggi; non viene effettuato
un restore di prova e non si importano dati. Il limite è 12 MiB di dati
serializzati e 20.000 righe complessive; l'hosting può imporre limiti inferiori
di upload, tempo PHP o memoria. Per archivi più grandi usa un dump MySQL e copia
privata del config via hosting, custoditi e cifrati offline. Questa versione
non effettua backup automatici, non spedisce archivi e non modifica il cron.

## Recupero da guasto (solo nuova installazione)

- Ferma **tutti** gli agent interessati e il vecchio cron; verifica che nessun
  OBS rimanga in streaming inavvertitamente. Una macchina offline con cache può
  continuare a operare anche se la webapp è irraggiungibile. Non lasciare due
  installazioni operative contemporaneamente.
- Prepara una nuova cartella con gli stessi file della versione 0.12.0, senza
  config.php, e un database **completamente vuoto**, dedicato. Non cancellare
  file o tabelle esistenti per tentare di ripristinare.
- Apri `public/install.php`, completa la prova di controllo hosting, inserisci
  i nuovi parametri DB e URL HTTPS, espandi “Ripristina da backup StreamControl”,
  carica file e passphrase, conferma. La vecchia chiave applicativa e il fuso
  orario del backup sono recuperati; le credenziali del nuovo database sono
  impostate dal wizard. Il ripristino non sovrascrive alcuna installazione.
- Se il ripristino fallisce dopo la creazione delle tabelle, la DDL MySQL può
  lasciare uno schema parziale nel DB nuovo: ripeti solo con un altro DB vuoto.
  Non è un ripristino in-place e questa release legge il formato 0.12.0.
- Accedi con email, password e autenticatore presenti al momento del backup
  (attendi un nuovo codice TOTP se necessario). Rigenera i codici di recupero
  MFA, controlla account, ruoli e credenziali ripristinati.
- Le vecchie associazioni sono revocate. Riassocia ogni agent con un nuovo
  codice e un nuovo identificativo. Nella pagina Backup puoi trasferire
  esplicitamente modelli YouTube e regole allarmi alla nuova regia, senza
  spostare i precedenti eventi, mantenendo quindi lo storico originale.
  Rileva nuovamente profili/raccolte e verifica il modello.
- Gli eventi futuri/in corso al momento della copia sono conservati come
  annullati, i comandi pendenti annullati o incerti. I job YouTube non vengono
  ripresi automaticamente. **Controlla su YouTube Studio le dirette già
  create e i link già diffusi prima di riprogrammarle**: il backup non
  modifica nulla su YouTube e non garantisce di riutilizzare i link pubblicati.
- Verifica OAuth e, se necessario, aggiorna l'URI di redirect Google Cloud e
  riautorizza. Rigenera il token cron/watchdog, configura il pannello hosting,
  riabilita notifiche e aggiornamenti solo dopo verifica manuale.
  Riprogramma esplicitamente il palinsesto prima di attivare lo scheduler.
- Collauda questa procedura in una cartella/database di staging, senza
  autorizzare agent di produzione né avviare cron.

## Backup locale agent Windows x64

In Setup, espandi “Backup impostazioni locali”. L'archivio cifrato `.scagent`
include solo impostazioni già salvate: percorso, porta e password WebSocket OBS,
preferenze di avvio in tray e chiusura/minimizzazione. Usa passphrase distinta.
Su un agent non associato, importa la bozza, verifica il percorso e salva
esplicitamente le impostazioni OBS e dell'applicazione. I consensi remoti nei
campi importati sono disattivati; l'importazione non salva e non esegue nulla.
L'avvio automatico Windows, la selezione rete e la configurazione aggiornamenti
rimangono invariati. Configura ex novo associazione, permessi, fiducia nella
chiave pubblica e palinsesto. Non vengono esportati né importati token, chiavi
di firma, journal SQLite, cache palinsesto, proprietà dello streaming o consensi.
Profili, raccolte scene, file locali e configurazioni Advanced Scene Switcher
sono di OBS: esportali separatamente da OBS e salva i contributi multimediali.

## Test

CI: lint PHP, test crittografici, suite HTTP (autorizzazione, export e verifica),
migrazione e ripristino su DB CI vuoto separato MySQL/MariaDB, test .NET della
crittografia locale, build Windows, installer, test scheduler e protocollo OBS.
Nessun test di ripristino va effettuato sul database di produzione.
