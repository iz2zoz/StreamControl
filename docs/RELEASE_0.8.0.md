# StreamControl 0.8.0 Alpha — Monitoraggio e notifiche

## Aggiornamento

A dirette ferme e senza override attivi, eseguire il backup del database,
dei file e della cache/credenziali locali. Sovrascrivere i file distribuiti
in webapp/public e webapp/private, conservando private/config.php,
assets/custom.css e le immagini personali. Caricare il sorgente completo
su GitHub, inclusa .github, attendere il collaudo CI e installare l'agent
0.8.0 dopo aver chiuso il precedente anche dall'area di notifica.

La migrazione crea quattro tabelle additive: sc_alert_settings,
sc_alert_rules, sc_alert_incidents, sc_alert_outbox. Richiede i normali
permessi CREATE TABLE già usati nelle versioni precedenti. Le configurazioni
YouTube/OBS, gli eventi, gli override e le associazioni restano invariati.
Non reinstallare da zero. Gli agent precedenti possono continuare a
comunicare con la webapp, ma installare 0.8.0 per l'aggiornamento SQLite.

## Centro allarmi

Dal menu **Allarmi**: riepilogo, filtri per regia e stato, storico di 90
giorni degli incidenti chiusi, ora di apertura e ultimo riscontro, stato
della notifica e numero di tentativi. Administrator-only: **Controlla ora**
esegue il monitoraggio e può inviare le notifiche; operatori e utenti in
consultazione possono leggere il centro allarmi senza modificare le regole.
Il riepilogo è presente anche nella dashboard delle regie.

| Categoria | Criterio |
| --- | --- |
| Regia offline | Ultimo heartbeat oltre 180 s; ripristino con heartbeat entro 75 s |
| Preparazione OBS | Esito negativo di preparazione, oppure nessun esito entro 120 s dalla scadenza effettiva (240 s in avvio/ripresa override) |
| Avvio streaming | Esito negativo di start, oppure nessun esito entro 120 s dalla scadenza effettiva (240 s in avvio/ripresa override) |
| Interruzione | Start confermato dall'agent e successivo campione OBS recente con streaming fermo/riconnessione, durante la finestra effettiva |
| Qualità encoder | Riconnessione OBS; oppure streaming in corso con congestione ≥50%, frame saltati nell'ultimo campione o bitrate pari a zero |
| YouTube | Job error/uncertain o non pronto dopo preparazione + 60 s; stato remoto già osservato come revocato/mancante/completo prima dello stop quando il job era pronto |
| Cron | Frequenza attesa + 120 s di tolleranza dall'ultimo controllo automatico |

Il monitor è passivo: **non modifica lo scheduler, non avvia né ferma
OBS, non esegue ulteriori richieste a Google**. Distingue "esito mancante" da
"fallimento confermato". Un heartbeat mancante non dimostra uno stream
interrotto. Una telemetria non recente non dimostra che un allarme sia
rientrato. Non effettua playback o verifica del contenuto sul sito YouTube.
Le sovrapposizioni, sospensioni, gli stop anticipati e le estensioni
dell'override sono considerate; un'azione manuale esplicita non è un guasto.
Per un evento non più monitorabile, una regola disabilitata o una fine
intenzionale, l'incidente viene chiuso senza dichiarare un falso ripristino.

Dopo l'installazione non vengono ricostruiti gli errori degli eventi già
terminati prima dell'attivazione. I risultati degli eventi recenti vengono
esaminati per un massimo di 24 ore dalla chiusura, oltre a quelli in corso,
ai futuri errori YouTube e agli override attivi.

## Configurazione notifiche

In **Setup sistema → Notifiche** (solo amministratori):

1. Indica l'intervallo effettivo del cron, ad esempio 10 minuti su Aruba.
   Il valore impostato non cambia la schedulazione del server hosting.
2. Configura Telegram e/o e-mail, abilita il canale e salva.
3. Premi **Invia test** per ciascun canale. Controlla la ricezione reale.
4. Nelle regole predefinite, scegli per ogni categoria se monitorare e
   notificare via Telegram o e-mail. Inizialmente il monitoraggio è attivo,
   ma tutte le notifiche sono disabilitate; nessun invio automatico prima di
   configurare destinazioni e regole.
5. Seleziona una regia, carica le regole e personalizza le categorie.
   Salvando si crea una configurazione indipendente dai predefiniti;
   Ripristina predefiniti riattiva l'ereditarietà. Disattiva l'allarme offline
   per le regie abitualmente spente, se non ti interessa essere avvisato.

### Telegram

Crea un bot dedicato con @BotFather, usa /newbot e conserva il token. Apri
il bot e premi Avvia o aggiungilo a un gruppo/canale dove può inviare messaggi.
Il campo chat ID accetta l'ID numerico (anche negativo) oppure @username di
un canale/gruppo pubblico accessibile al bot. Per una chat privata, dopo
/start, usa il metodo getUpdates di Telegram Bot API per trovare
message.chat.id; nei gruppi manda un comando indirizzato al bot.
Usa un bot dedicato senza webhook. Non inserire mai il token in screenshot,
URL del browser, log o repository: è una credenziale. Puoi usare ad esempio
PowerShell in locale con il token inserito come SecureString:

```powershell
$secure = Read-Host "Token bot" -AsSecureString
$ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try {
    $token = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
    $response = Invoke-RestMethod -Method Post -Uri ("https://api.telegram.org/bot" + $token + "/getUpdates") -ErrorAction Stop
    $response.result | ForEach-Object {
        if ($_.message.chat) { $_.message.chat | Select-Object id,type }
        if ($_.channel_post.chat) { $_.channel_post.chat | Select-Object id,type }
    }
} catch {
    Write-Host "Richiesta non riuscita. Verifica token e connessione."
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    Remove-Variable token,response,secure -ErrorAction SilentlyContinue
}
```

Copia l'ID della chat corretta; prima del test verifica che il bot abbia i
permessi per scriverci. Il token è cifrato con chiave derivata dall'app key e
non viene mostrato, né trasmesso agli agent. Il testo contiene categoria,
regia, titolo eventuale dell'evento, dettagli essenziali e link al centro
allarmi. Non contiene stream key, token OAuth o altri segreti.

Documentazione: https://core.telegram.org/bots/api#sendmessage

### E-mail Aruba

La 0.8.0 usa la funzione PHP mail() dell'hosting, senza un client SMTP
incorporato. Imposta un mittente autorizzato del tuo dominio e un singolo
destinatario (eventualmente una lista di distribuzione già configurata).
Aruba dispone di un test mail() dal pannello Hosting Linux → Strumenti e
impostazioni → Gestione PHP. Controlla anche spam, policy del mittente e
ricezione effettiva. Se l'hosting non consente mail() o il recapito richiesto,
si dovrà aggiungere un trasporto SMTP autenticato.

Guida: https://guide.aruba.it/hosting-e-domini/hosting/gestione-strumenti-hosting/pubblicazione-gestione-sito/gestione-php-linux-gestiti-hyper

La dicitura "Accettata dal servizio" significa solo che Telegram o mail()
hanno accettato il messaggio, non che sia stato letto o recapitato.

## Cron esistente e watchdog indipendente

Non cambiare il processo Aruba, se già funzionante: il file
`public/youtube_worker.php` esegue anche il controllo allarmi dopo il ciclo
YouTube, separando gli esiti. Il controllo manuale non aggiorna l'ora
dell'ultimo passaggio cron. Il monitoraggio standard è campionato solo a
ogni cron; un guasto breve tra due campioni può sfuggire, con un ritardo
potenzialmente pari all'intervallo cron più margine e coda.

**Opzionale, consigliato per supervisione tempestiva:** da una macchina
sempre accesa (ad es. Proxmox), programma una richiesta verso
`public/alerts_worker.php` ogni 60 secondi. Il watchdog controlla gli
allarmi e la coda senza interagire con YouTube e senza rinnovare il timestamp
del cron principale; può inviare la notifica di mancato cron anche quando
il cron Aruba si è fermato, purché hosting e DB restino raggiungibili.
Usa la stessa chiave HTTP X-StreamControl-Cron generata in Setup sistema →
Cron (richiede OAuth configurato, come nella 0.7.x). Esempio script su Linux:

```sh
#!/bin/sh
set -eu
KEY="$(cat /percorso/privato/sc-cron.key)"
printf 'header = "X-StreamControl-Cron: %s"\n' "$KEY" | \
  curl --config - --silent --show-error --fail-with-body --max-time 60 \
  -X POST "https://tuo-dominio.example/SC/public/alerts_worker.php"
```

Proteggi il file chiave con permessi 600, non inserirlo nel repository.
Puoi usare anche un monitor HTTP autenticato, come Uptime Kuma, con
metodo POST, stesso header e intervallo breve (prevedere 2–3 tentativi
in caso di sovrapposizioni temporanee). HTTP 503 indica cron principale
in ritardo; 409 può indicare un controllo concorrente. Nessun GET pubblico
esegue il monitor. In CLI locale non serve chiave.

Se l'hosting è del tutto irraggiungibile, anche il watchdog non può inviare
da StreamControl: configura un allarme separato sul monitor esterno. Senza
watchdog o controllo manuale, il cron fermo non può avvertire tramite la
propria esecuzione; il ritardo compare in dashboard e viene registrato al
successivo passaggio automatico. Il successivo controllo conferma il ripristino.

## Persistenza e invio

Una chiave incidente per categoria, regia, evento e revisione impedisce
aperture duplicate mentre il problema persiste. Ciascun canale ha al
massimo una notifica di apertura e di ripristino per incidente; il ripristino
viene notificato solo se l'apertura era stata accettata sullo stesso canale
con la stessa configurazione. Il worker non invia automaticamente messaggi
di apertura per incidenti già chiusi. Elabora fino a 4 consegne per controllo,
dando priorità ai critici; le altre rimangono in coda. Rifiuti espliciti
ritentabili (Telegram 429 / mail() false) al massimo tre tentativi, a
intervalli di almeno 5 minuti. Timeout o esiti ambigui e crash durante l'invio
restano da verificare, senza ripetizioni automatiche. Modificare le
destinazioni invalida le precedenti consegne in attesa. Regole disabilitate
e regie revocate non ricevono notifiche pendenti. Nessuna garanzia di
consegna esattamente una volta da provider esterni.

## SQLite e collaudo

L'agent e Scheduler.Tests dichiarano esplicitamente
SQLitePCLRaw.bundle_e_sqlite3 3.0.5 (SQLite nativo >=3.53.4), eliminando
la dipendenza precedente in fase di risoluzione dei pacchetti.
Il CI verifica la versione realmente caricata con SELECT sqlite_version()
e rifiuta il vecchio SQLitePCLRaw.lib.e_sqlite3 nel grafo ripristinato.
Questo cambio è mirato al warning CVE-2025-6965. Non viene alterato il
formato della cache; verificare restore NuGet, apertura della cache
esistente, test scheduler e pubblicazione Windows prima della produzione.

Riferimenti:
- https://www.nuget.org/packages/SQLitePCLRaw.bundle_e_sqlite3/3.0.5
- https://github.com/advisories/GHSA-2m69-gcr7-jv3q

Test di collaudo:
- Aggiornamento su copia, aprire Regie e Allarmi, verificare assenza di errori.
- Configurare e verificare le due destinazioni con i messaggi di test.
- Con una regia di prova abilitare l'allarme offline, spegnere l'agent,
  attendere 180 s più la scansione, verificare una notifica di apertura,
  ripetere la scansione e verificare che non sia duplicata.
- Riavviare l'agent, verificare notifica di ripristino.
- Programmare un evento privato/non in elenco e testare preparazione
  fallita, avvio non confermato, riconnessione, sospensione e stop anticipato.
- Provare il cron ed eventualmente il watchdog; sul sistema di test fermare
  il cron principale e verificare HTTP 503 / notifica, poi riattivarlo.
- Verificare che un utente in sola consultazione non possa modificare o
  innescare le notifiche; provare regole personalizzate da mobile/tablet.
- CI verde, inclusi test PHP/MySQL e build Windows con versione SQLite.

I test CI aggiunti usano un trasporto fittizio, non inviano e-mail reali o
messaggi Telegram. Il collaudo dei provider sul tuo hosting resta necessario.
