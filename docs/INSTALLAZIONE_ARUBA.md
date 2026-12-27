# Webapp: installazione di prova su Aruba (0.1.0)

## Requisiti prima di caricare
- Hosting Linux/Apache, PHP 8.2 o successivo a 64 bit (preferire una versione
  PHP ancora supportata), PDO MySQL e OpenSSL, database MySQL o MariaDB
  con InnoDB, utf8mb4 e privilegi CREATE/SELECT/INSERT/UPDATE/DELETE.
- Un database **dedicato e vuoto** e un account DB dedicato, se possibile.
  Se si usa un database esistente, fare backup e verificare che nessuna tabella
  inizi con `sc_`. Il setup non cancella tabelle, ma non è un migratore.
- Certificato HTTPS valido per l'URL effettivo (incluso sottodominio).
- Il server PHP deve vedere `$_SERVER['HTTPS'] = on` o `1`. Non si accettano
  header X-Forwarded-Proto provenienti dal client.
- Nessun cron richiesto in 0.1. Il dominio, il piano, il database e le estensioni
  PHP di Aruba devono essere verificati nell'account; non sono stati rilevati
  o configurati automaticamente.

## Distribuzione
A. Raccomandata: carica entrambe le directory `webapp/public` e
`webapp/private` mantenendole sorelle, configura il document root del
sottodominio sulla sola `public`. L'indirizzo sarà ad es.
`https://streamcontrol.donluca.it`. Verifica che il sito non serva altri
alias della directory privata.

B. Se il piano non permette un document root personalizzato: carica entrambe
le cartelle sotto una directory dedicata (es. `/streamcontrol/`). L'URL sarà
`https://donluca.it/streamcontrol/public`. Mantieni l'esatto rapporto tra
`public` e `private`; il file nascosto `private/.htaccess` contiene
`Require all denied`. Prima di inserire dati reali, visita
`https://donluca.it/streamcontrol/private/schema.sql`: deve restituire
**403 o 404**, non il contenuto SQL. Prova anche `private/` e
`private/config.example.php`. Se la protezione non funziona, **fermati**.
Se il file manager/FTP non mostra i file nascosti, attiva la visualizzazione
e verifica che entrambi i .htaccess siano stati caricati.
Non caricare test, .git, zip del codice completo o configurazioni di backup
nella directory pubblica.

## Configurazione
1. Da PC copia `webapp/private/config.example.php` in `config.php`.
2. Compila db_host, db_port, db_name, db_user, db_password con i parametri
   del database Aruba. Il DSN usa l'host fornito da Aruba, spesso diverso da
   localhost. Se la password contiene apostrofi o backslash, esegui
   correttamente l'escape nella stringa PHP a singoli apici (\' e \\).
3. Genera **due** segreti differenti, 32 byte casuali ciascuno, in formato
   esadecimale (64 caratteri minuscoli). Su Linux/macOS, esegui
   `openssl rand -hex 32` due volte. Su Windows PowerShell:
   ```powershell
   $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
   1..2 | ForEach-Object {
     $bytes = New-Object byte[] 32
     $rng.GetBytes($bytes)
     ([BitConverter]::ToString($bytes)).Replace("-", "").ToLowerInvariant()
   }
   $rng.Dispose()
   ```
   Inserisci uno in app_key e l'altro in setup_key. Conserva app_key in
   un password manager o backup cifrato: serve a decifrare il TOTP.
   Non inviare questi valori in chat, non committarli e non pubblicarli.
4. Imposta base_url sull'URL HTTPS reale della cartella public, senza slash
   finale. Lascia timezone Europe/Rome. Imposta setup_enabled a true.
5. Carica config.php nella cartella privata, con FTPS/SFTP; restringi i permessi
   al solo utente/PHP quando il provider lo consente. Verifica nuovamente
   che la cartella privata sia inaccessibile via HTTP.

## Installazione guidata
- Apri in HTTPS `<base_url>/setup.php`; inserisci setup_key.
- Il server crea lo schema (tabelle prefissate sc_) in modo ripetibile e
  mostra una chiave TOTP. Nell'app autenticatore (Microsoft Authenticator,
  Aegis, Google Authenticator o equivalente) aggiungi un account manuale
  per StreamControl: temporale / 30 s / 6 cifre / SHA-1.
- Inserisci email amministratore, password lunga e il codice dell'app.
  La password usa Argon2id se disponibile, altrimenti bcrypt.
- Conserva offline i dieci codici di recupero mostrati dopo la creazione.
  Non sono più visualizzabili; ognuno funziona una sola volta con la password.
- **Subito dopo**, modifica il config: setup_enabled=false, setup_key='' e
  ricaricalo; setup.php deve restituire 404. Il database blocca comunque
  la creazione di un secondo amministratore da setup.
- Apri `<base_url>/index.php` e accedi con un nuovo codice TOTP (attendere
  il successivo se quello usato durante il setup è ancora visualizzato).
- Genera un codice di associazione con l'etichetta "Regia test".
  Copia il codice nell'agent. Non inserirlo in email o link.

## Se qualcosa non funziona
- 403 in HTTP: è intenzionale; aprire HTTPS. Su HTTPS, controlla il modo
  in cui Aruba segnala HTTPS a PHP. Non disabilitare il controllo TLS.
- 500: controlla i log PHP del tuo hosting. Possibili cause: config con
  sintassi errata, credenziali o permessi DB, opzioni Apache non concesse.
  Non abilitare display_errors su un sito pubblico.
- 503: controlla versione PHP, estensioni, presenza e formato del config.
- Agent riceve 401: codice scaduto/usato o revoca; genera un nuovo codice.
- Database: l'installer richiede GET_LOCK; se il piano lo vieta, la versione
  deve essere adattata prima di riprovare, non rimuovere i lock.
- Codice TOTP non valido: controlla ora del telefono e server NTP.
  L'orario del server è memorizzato in UTC e visualizzato Europe/Rome.

## Backup e reset
Backuppare insieme database e config (app_key inclusa, separata e cifrata).
Non resettare il database con una regia operativa. Per l'alpha, se tutti i
fattori sono persi, non c'è ancora un reset account via UI: il ripristino
richiede il backup o una procedura amministrativa da definire e validare.
In ambiente di test dedicato, si può reinstallare con nuovo DB dopo avere
revocato/dissociato gli agent; non applicare a dati di produzione.
