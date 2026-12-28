# StreamControl 0.10.0 alpha — aggiornamenti remoti agent

## Primo aggiornamento

1. Eseguire un backup del database e dei file di installazione in uso.
2. Caricare il pacchetto webapp su Aruba, preservando config.php, miniature,
   immagini personalizzate e custom.css. Accedere come amministratore e aprire
   **Aggiornamenti**: le tre nuove tabelle sono create senza sostituire i dati
   esistenti. Servono i normali permessi CREATE TABLE/INSERT/SELECT/UPDATE.
3. Caricare i sorgenti completi nel repository `iz2zoz/StreamControl`, inclusa
   la cartella nascosta .github, attendere il CI verde.
4. Questa prima installazione è manuale. Scaricare l'installer dal normale
   artifact Windows, chiudere OBS e l'agent fuori dalle dirette e installare
   nella directory predefinita per l'utente:
   `%LOCALAPPDATA%\Programs\StreamControl Agent`.
   Il nuovo installer include StreamControl.Updater.exe. I dati e le chiavi
   locali non sono nella directory del programma e non si deve riassociare
   la regia. L'installazione portabile o in una directory personalizzata
   rimane supportata per l'uso ordinario, non per l'aggiornamento remoto.
5. Le regie precedenti continuano ad avere accesso alle normali funzioni; non
   possono aggiornarsi da sole fino a questa installazione.

## Una sola volta: generare la chiave di distribuzione

Scegliere una macchina affidabile, con OpenSSL (ad esempio Git Bash, WSL o
un computer Linux). Creare la coppia RSA in una cartella **fuori** dal repository:

```bash
openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:3072 -out streamcontrol-release.key
openssl pkey -in streamcontrol-release.key -pubout -out streamcontrol-release.pub.pem
openssl pkey -pubin -in streamcontrol-release.pub.pem -outform DER | openssl dgst -sha256
```

Custodire la chiave privata con una copia di sicurezza cifrata e accesso
ristretto: è l'autorità che abilita l'esecuzione di software su tutte le
regie. Non inviarla in chat, non caricarla su Aruba, non inserirla nella
webapp, non committarla, non copiarla sulle regie.

Su GitHub: Settings → Environments → New environment, nome
`streamcontrol-release`. Aggiungere **come environment secret** il
contenuto PEM privato, nome `SC_UPDATE_SIGNING_KEY`. Limitare la
pubblicazione al branch affidabile (es. main), proteggere il branch e
impostare l'approvazione umana del deployment ove disponibile nel proprio
piano. Non autorizzare workflow o commit non revisionati ad accedere al
secret. Chi può modificare/eseguire il job di firma con il secret può
firmare software: la firma non protegge da quella compromissione.
Per la massima separazione si può firmare offline con scripts/sign_release.py
e pubblicare manualmente i due file, senza custodire il segreto su GitHub.

Nella pagina **Aggiornamenti** della webapp, incollare la sola chiave
`streamcontrol-release.pub.pem`, salvare. Nella scheda Setup dell'agent,
espandere **Aggiornamenti agent** e incollare la stessa chiave pubblica
da una fonte indipendente e fidata, confrontando l'impronta SHA-256
con il comando OpenSSL. Non fidarsi di una chiave ricevuta dalla stessa
webapp se compromessa. Scegliere la modalità locale:

- Disattivati: nessuna installazione.
- Solo notifica (predefinita): segnala la disponibilità verificata.
- Su comando amministratore: consente di accodare da dashboard, senza
  finestra oraria ma con le protezioni OBS/palinsesto.
- Automatici in manutenzione: scarica/installa una nuova release una volta
  per manifest; orari interi locali, predefiniti 02:00–04:00, anche a cavallo
  della mezzanotte. Richiede almeno 15 minuti prima della fine finestra.
  Un nuovo tentativo dopo un fallimento richiede un comando amministratore.

La chiave privata non è necessaria sulla webapp e sugli agent. Per
ruotare una chiave, riconfigurarla **localmente** su ogni regia e in
dashboard; il catalogo viene resettato e le richieste in attesa annullate.
Le installazioni già autorizzate non si possono annullare.

## Pubblicare una release

La normale azione StreamControl CI prepara artifact **non pubblici** senza
alcun secret di firma. La seconda azione, **Publish signed Windows release**,
va lanciata manualmente dalla scheda Actions solo dopo un CI riuscito e
revisione del commit. Rilegge la versione del csproj, compila e testa Windows,
prepara l'installer, poi firma e crea una Release GitHub (tag vX.Y.Z), con:

- StreamControl-Agent-X.Y.Z-win-x64-setup.exe
- streamcontrol-update.json

Non ripubblicare la stessa versione con binari differenti. Ad ogni release
aggiornare coerentemente versione dell'agent e nome/versione dell'installer.
La numerazione è X.Y.Z (la dicitura Alpha non è parte del tag). La release
deve essere pubblica/Latest, non draft né prerelease GitHub, perché il
canale di discovery è releases/latest/download e le regie non usano token
GitHub. Per repository privati questa implementazione di download non basta.
Il manifest può essere importato manualmente se Aruba non può contattare
GitHub; l'installer deve comunque essere scaricabile pubblicamente dalla
regia. La prima release 0.10.0 può essere pubblicata per verificare il flusso:
l'aggiornamento vero richiede una versione successiva.

Con firma offline: usare la build verificata, il nome esatto dell'asset e
il comando `python3 scripts/sign_release.py INSTALLER VERSION PRIVATE_KEY streamcontrol-update.json`.
Pubblicare entrambi gli asset nel tag corrispondente. Non inviare il file
privato insieme ai due asset.

Per riferimenti: [GitHub Releases](https://docs.github.com/en/repositories/releasing-projects-on-github),
[GitHub environments](https://docs.github.com/en/actions/deployment/targeting-different-environments/managing-environments-for-deployment),
[Inno Setup CLI](https://jrsoftware.org/ishelp/index.php?topic=setupcmdline).

## Collaudo e funzionamento

- In dashboard, **Controlla GitHub ora** rileva la release e verifica la
  firma. Opzionale il controllo automatico tramite lo stesso worker
  youtube_worker.php già esistente (nessun nuovo cron). Il watchdog
  alerts_worker.php non controlla le release. Il controllo automatico
  tenta al massimo ogni 15 minuti, subordinato alla frequenza cron reale.
  In caso di errore resta l'ultima release validata.
- Dopo il prossimo contatto (~47 s), la dashboard mostra la versione,
  modalità, impronta corrispondente e disponibilità. Il pulsante di
  installazione accoda una richiesta singola (o tutte le regie compatibili).
  La richiesta scade dopo 24 ore; può essere annullata solo prima del claim.
- Firma RSA SHA-256 del manifest, repository/URL/host HTTPS vincolati,
  dimensione e hash esatto del pacchetto verificati indipendentemente
  da agent e helper. Solo versioni strettamente successive. Nessun comando
  shell generico proveniente dalla webapp.
- Prima della consegna e dopo il download: OBS chiuso, niente registrazione
  o streaming, scheduler sincronizzato con revisione confermata, nessun
  override/movimento vicino, almeno 30 minuti fino alla preparazione di
  un evento. Se qualcosa cambia, l'agent non passa all'installazione.
  Non creare dirette imminenti durante una manutenzione già autorizzata.
- L'helper separato copia i precedenti binari, esegue il setup silenzioso
  non elevato, verifica che il nuovo agent avvii la UI e legga la
  configurazione e SQLite (senza avviare OBS o lo scheduler), quindi
  riavvia l'agent. Mantiene l'ultima copia di sicurezza riuscita; ripristina
  i binari precedenti se installer/probe falliscono con un esito noto.
- Credenziali DPAPI, preferenze, configurazione OBS, SQLite e avvio
  automatico restano nella directory utente; non vengono reinstallati.
  In caso di spegnimento, crash di Windows/installer bloccato o fallimento
  del ripristino serve intervento manuale. Il ripristino dei binari non
  è un ripristino atomico del registro/disinstallatore Inno, né recupera
  eventuali migrazioni dati future non retrocompatibili. Lo storico
  può mostrare "Esito non ricevuto". Controllare il PC prima di riprovare.
  Per recupero: chiudere agent e installer, usare l'installer della
  precedente release o verificare la copia `backup` in
  `%LOCALAPPDATA%\StreamControl\updates\job-<id>`. Conservare i dati
  utente. I tentativi falliti possono lasciare file per recupero manuale;
  rimuovere i job vecchi solo dopo verifica che nessun updater sia attivo.

## Prove consigliate prima di abilitare tutte le regie

1. Prima configurare Solo notifica sulla regia di test (PC CASA).
2. Pubblicare una successiva versione firmata, controllare che il catalogo
   la rilevi e che una chiave diversa o un manifest modificato non siano
   accettati.
3. Passare a Su comando, accodare con OBS aperto: deve restare in attesa.
   Ripetere con una diretta entro 30 minuti: nessuna installazione.
4. Poi OBS chiuso e senza eventi vicini: attendere il riavvio e la conferma
   di versione in dashboard; verificare associazione, configurazione,
   palinsesto e tray. Verificare anche la finestra automatica.
5. Eseguire un test controllato di un'installazione/probe falliti in VM
   prima di attivare gli aggiornamenti automatici sulle regie operative.

La semantica della firma è indipendente da Authenticode/SmartScreen: il
setup non è firmato con un certificato Windows di editore commerciale.
Non è stato collaudato dal vivo un aggiornamento su Windows in questo
ambiente di sviluppo. I test CI verificano il protocollo, non sostituiscono
il collaudo operativo.
