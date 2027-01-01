# StreamControl — 0.12.3 alpha

Piattaforma autonoma di broadcast automation distribuita per YouTube e OBS.
Autore/progetto: Luca Fossati (IZ2ZOZ). Il codice di YouTube Live Manager 0.2.8
rimane separato; questa release non dipende da WordPress e integra le API YouTube lato server.

## Cosa c'è nella versione 0.12.3

- Recupero esplicito di un avvio fallito: riprepara OBS anche dopo una riapertura manuale, senza cambiare il link YouTube. [Guida 0.12.3](docs/RELEASE_0.12.3.md).

- Nuovo menu responsive (Programmazione, Controllo live, Monitoraggio, Setup e account), con indicatore allarmi aggiornato e voci filtrate per ruolo. Solo webapp; agent invariato.

- Correzione override: avvio anticipato di eventi sincronizzati, motivi di indisponibilità e protezione contro la ripetizione. Pulizia registro, allarmi storici, rimozione e riprogrammazione eventi conclusi.

- Backup centrale cifrato, verifica archivio e ripristino guidato su database vuoto.
  Backup portabile delle impostazioni locali dell’agent. Nessun riarmo automatico di eventi o comandi.

- Storico e statistiche: esiti scheduler, sessioni encoder, interventi, filtri
  regia/canale/periodo, aggregati di telemetria ogni 30 secondi e CSV.
  Conservazione configurabile e pulizia a lotti dal cron già presente.
  Dati di encoder osservati, non una conferma di riproduzione su YouTube.

- Webapp PHP/MySQL indipendente, senza Composer, Node o processo persistente.
- Personalizzazione grafica tramite immagini locali opzionali, varianti verticali e custom.css persistente.
- Installazione web guidata protetta da prova FTP, chiavi casuali server-side e QR MFA locale; login
  obbligatoriamente con password più TOTP oppure codice di recupero monouso.
- Account multipli con tre ruoli, inviti e reset monouso, cambio password,
  sostituzione MFA, recupero amministratore via prova di controllo hosting.
- Dashboard delle macchine: online, in ritardo, offline, revocata; host, versione,
  ultimo heartbeat; aggiornamento automatico e registro delle attività.
- Setup sistema con schede Associa regia, Associa YouTube, Cron e guida Google Cloud integrata. Associazione regia con codice casuale di 256 bit, valido 10 minuti; annullamento e revoca.
- Integrazione OBS WebSocket 5.x: stato, apertura/chiusura ordinaria,
  start/stop streaming e controllo dalla dashboard con consenso locale.
- Scelta di profili/raccolte scene esistenti, solo a output fermi; telemetria OBS
  e traffico misurato della scheda di rete sul riepilogo e dettaglio regia.
- Catalogo di profili e raccolte memorizzato su disco e nel database anche a OBS chiuso.
- Multiview Program/Preview su richiesta (JPEG, 320 px, circa 4 s, consenso locale).
- Agent con schede Controllo OBS, Setup e Palinsesto.
- Scheduler OBS con agenda unificata, eventi singoli e ricorrenti, profili e raccolte,
  offset tecnici, rilevamento conflitti, revisione e conferma di sincronizzazione.
- Cache SQLite transazionale e timer locale; nuovi avvii offline entro 24 ore
  dal sync, esiti durabili, pausa e passaggio manuale.
- Agent WPF Windows 64 bit: HTTPS outbound, credenziali protette con DPAPI CurrentUser,
  heartbeat ogni 10 secondi con telemetria o controllo remoto (altrimenti 30) e retry progressivo se manca la rete.
- Icona Windows, tray, opzioni per avvio automatico al login e background.
- Ricette di compilazione .NET 10 e installer Inno Setup; GitHub Actions per
  test, pacchetto webapp, build Windows portabile e installer.

- Cataloghi modelli YouTube aggiornati automaticamente al cambio di canale o regia, con verifica lato server.
- Evento YouTube singolo: link creato al prossimo passaggio cron o su richiesta immediata, indipendentemente dall’orizzonte delle ricorrenze. Copia URL direttamente dal palinsesto.
- YouTube Data API v3: OAuth multicanale, chiavi riutilizzabili esistenti,
  playlist, modelli con miniatura, coda persistente, broadcast singoli e ricorrenti,
  auto start/stop, stato e replay non in elenco opzionale.
- Palinsesto comune: eventi YouTube creati in anticipo e abilitati sul piano
  eseguibile solo dopo associazione verificata; gli eventi in attesa sono visibili
  sull'agent 0.4.0 e successivi. Worker cron CLI oppure HTTPS autenticato.
- Regia live: Program/Preview, scene, transizioni esistenti, TAKE e Program diretto; start/stop streaming e registrazione, visibilità degli elementi di scena Program e Preview.
  Consenso locale separato, stato recente e contesto verificati; interventi scene
  durante la live pianificata senza cambiare la proprietà dello scheduler.

- Mixer audio remoto in Regia live: fader in dB, mute esplicito, picchi dBFS campionati su richiesta; consenso locale aggiuntivo, verifica identità sorgente e stato.

**Non ancora presente:** controllo delle sorgenti annidate, T-bar e gestione avanzata delle transizioni, import automatico di dirette esterne,
rigenerazione stream key, comandi manuali testing/go live/complete, trigger ASS,
permessi per singola regia,
passkey, servizio Windows a utente disconnesso. La release 0.12.3 è alpha:
verificare OAuth e la diretta reale su un canale privato prima della produzione.

- Override di singola occorrenza (locale e remoto): start anticipato, sospensione e ripresa, prolungamento temporaneo/indeterminato e stop anticipato con proprietà verificata, cache durabile e conferma della regia.

- Preferenza chat YouTube Sì/No (default No), avviso non bloccante e conferma manuale in Studio per ciascun evento; non è un comando API.
- Correzione del test Windows per la riserva dello scheduler in presenza di una cache scaduta.

- Centro allarmi con regole ereditarie per singola regia, coda persistente di notifiche Telegram/e-mail, rilevamento guasti e ripristini, cron esistente e watchdog HTTPS opzionale.
- Aggiornamento della dipendenza nativa SQLite, con controllo della versione effettivamente caricata dal test Windows.

- Aggiornamenti remoti agent tramite GitHub Releases e manifest RSA firmato, con consenso locale, controllo palinsesto e OBS, finestra manutenzione, storico, verifica post-installazione e ripristino dei binari in caso di errore.

- Supporto agli aggiornamenti remoti da directory personalizzate installate tramite Inno Setup; controllo registrazione locale e permessi, ripristino indipendente dal volume, diagnostica distinta.

- Diagnostica locale copiabile senza credenziali, stato aggiornamenti dettagliato in dashboard, controllo centrale prima del download e riconferma prima dell’installazione.

## Aggiornamento

[Guida menu 0.12.2](docs/RELEASE_0.12.2.md).

[Guida correzioni 0.12.1](docs/RELEASE_0.12.1.md).

[Guida backup e ripristino 0.12.0](docs/RELEASE_0.12.0.md).

[Storico e statistiche 0.11.0](docs/RELEASE_0.11.0.md).

[Guida aggiornamento e collaudo 0.10.2](docs/RELEASE_0.10.2.md).

[Guida aggiornamento 0.10.1](docs/RELEASE_0.10.1.md).

[Guida configurazione e collaudo aggiornamenti remoti 0.10.0](docs/RELEASE_0.10.0.md).

[Guida aggiornamento 0.9.1 (tendine, palinsesto, diagnosi allarmi e cron)](docs/RELEASE_0.9.1.md).

[Guida aggiornamento 0.9.0 (mixer audio remoto)](docs/RELEASE_0.9.0.md).

[Guida aggiornamento 0.8.0 (monitoraggio, notifiche e sicurezza SQLite)](docs/RELEASE_0.8.0.md).

[Guida aggiornamento 0.7.1 (chat YouTube, correzione CI)](docs/RELEASE_0.7.1.md).

[Guida aggiornamento 0.7.0 (webapp e agent, override palinsesto)](docs/RELEASE_0.7.0.md).

[Guida aggiornamento 0.6.0 (webapp e agent, registrazione e visibilità sorgenti)](docs/RELEASE_0.6.0.md).

[Guida aggiornamento 0.5.2 (solo webapp, personalizzazione grafica)](docs/RELEASE_0.5.2.md).

[Guida aggiornamento 0.5.1 (solo webapp, cataloghi YouTube)](docs/RELEASE_0.5.1.md).

[Guida aggiornamento 0.5.0 (webapp e agent) e Regia live](docs/RELEASE_0.5.0.md).

[Guida aggiornamento 0.4.2 (solo webapp)](docs/RELEASE_0.4.2.md).

[Guida per aggiornare alla 0.4.0 preservando configurazioni e associazioni](docs/AGGIORNAMENTO_0.4.0.md).
[Configurazione YouTube, cron e collaudo](docs/YOUTUBE.md).
[Guida profili e telemetria](docs/TELEMETRIA_OBS.md).
[Guida al controllo OBS](docs/GESTIONE_OBS.md).
[Guida alla gestione utenti](docs/GESTIONE_UTENTI.md).

## Avvio rapido

1. Leggere [installazione Aruba](docs/INSTALLAZIONE_ARUBA.md).
2. Leggere [installazione Windows e build](docs/AGENT_WINDOWS.md).
3. Eseguire il [piano di collaudo](docs/COLLAUDO.md).
4. Eseguire il collaudo OBS su una regia di prova, con destinazione streaming privata/non in elenco.

## Struttura

```
webapp/
  public/      index.php, setup.php, api.php, assets/
  private/     configurazione, schema, sicurezza, accesso DB
agent/
  StreamControl.Agent/  progetto C# WPF .NET 10
installer/     script Inno Setup
docs/          installazione, API, test, sicurezza
tests/         test PHP e integrazione HTTP/MySQL
.github/workflows/ci.yml
```

[Protocollo API](docs/API.md) · [Sicurezza e limiti](docs/SICUREZZA.md).

## Stato del rilascio
Sorgente alpha da compilare e collaudare, non una release certificata.
I test presenti nel repository non attestano un loro esito positivo.
Non usare con regie di produzione prima di avere completato il piano di collaudo.
