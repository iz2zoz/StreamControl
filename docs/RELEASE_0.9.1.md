# StreamControl 0.9.1 alpha — correzioni

## Aggiornamento

Aggiornare i file della webapp, preservando config.php, miniature e
personalizzazioni locali. Aggiornare l'agent con l'artifact Windows dopo
CI verde, preferibilmente fuori da una diretta o da una preparazione imminente.
Non sono necessarie nuove associazioni, migrazioni database o variazioni
delle credenziali YouTube/MFA.

## Agent

- Tutte le tendine non editabili condividono un template WPF scuro, completo di
  popup, selezione, evidenziazione e focus: incluse le durate override, i profili
  OBS, le raccolte scene, la scheda di rete e il periodo del palinsesto.
- Nel palinsesto, una riga per diretta con data, orario e titolo. Restano le
  indicazioni essenziali: annullato, attesa YouTube, override o esito da
  verificare. Nessuna modifica alle fasi schedulate o al journal tecnico.
- La selezione della stessa occorrenza/revisione, l'override e il prossimo
  comando nella sezione Automazione locale restano disponibili.

## Centro allarmi e cron

Il problema segnalato è un controllo manuale non riuscito, prima di qualunque
passaggio automatico registrato. In assenza del log del server non è possibile
identificare con certezza la causa. Questa versione elimina dal monitoraggio
le funzioni JSON in SQL e i relativi confronti tra collazioni, usando invece
gli ID degli override già decodificati e validati in PHP. Gli override
prolungati oltre l'orario pianificato continuano a essere rilevati.

Se un controllo fallisce, l'amministratore vede ora un riferimento compatto
(es. `AL-read_events · DB 42S22 / 1054`). Le risposte dei worker possono
contenere `diagnostic` o `alerts_diagnostic`. Questi riferimenti indicano
la fase e, quando disponibile, lo SQLSTATE e il codice numerico del database;
non contengono query, messaggi originali, password o chiavi.

1. Aggiorna la webapp e apri Centro allarmi.
2. Premi Controlla ora. Il campo Ultimo controllo deve aggiornarsi.
   Se compare un errore, copia solo il riferimento diagnostico.
3. In Configura notifiche, imposta l'intervallo cron realmente utilizzato
   (ad esempio 30 minuti se il pannello Aruba non consente intervalli minori).
   Il ritardo viene rilevato dopo ulteriori 2 minuti.
4. Verifica che il cron PHP principale esegua `public/youtube_worker.php`
   oppure che il processo esterno invii POST allo stesso endpoint con
   `X-StreamControl-Cron`. Non inserire la chiave nell'URL.
5. Verifica l'ora di Ultimo passaggio automatico dopo un passaggio riuscito.
   `alerts_worker.php` è il watchdog indipendente: verifica gli allarmi ma
   non aggiorna il timestamp del cron principale. Anche Controlla ora non
   aggiorna tale timestamp.

Il cron configurato ogni 30 minuti non equivale a un rilevamento guasti
ogni minuto. Se occorrono controlli frequenti, usa il watchdog da un host
indipendente già disponibile (ad esempio Uptime Kuma su Proxmox).

## Verifiche

- CI: test PHP, integrazione MySQL e un ulteriore collaudo di migrazione
  MariaDB 10.11; test della diagnostica senza esposizione di dati e delle
  occorrenze prolungate fuori dal periodo originale.
- Verificare su Windows con OBS chiuso e aperto tutte le tendine, incluso
  il valore statico del prolungamento, navigando anche con Tab e frecce.
- Verificare che un evento selezionato resti utilizzabile per l'override
  dopo l'aggiornamento periodico della lista.
