# StreamControl — 0.3.0 alpha

Piattaforma autonoma di broadcast automation distribuita per YouTube e OBS.
Autore/progetto: Luca Fossati (IZ2ZOZ). Il codice di YouTube Live Manager 0.2.8
rimane separato; questa release non dipende da WordPress e non usa ancora le API YouTube.

## Cosa c'è nella versione 0.3.0

- Webapp PHP/MySQL indipendente, senza Composer, Node o processo persistente.
- Installazione web guidata protetta da prova FTP, chiavi casuali server-side e QR MFA locale; login
  obbligatoriamente con password più TOTP oppure codice di recupero monouso.
- Account multipli con tre ruoli, inviti e reset monouso, cambio password,
  sostituzione MFA, recupero amministratore via prova di controllo hosting.
- Dashboard delle macchine: online, in ritardo, offline, revocata; host, versione,
  ultimo heartbeat; aggiornamento automatico e registro delle attività.
- Pagina Associa regia dedicata, con codice casuale di 256 bit, valido 10 minuti; annullamento e revoca.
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

**Non ancora presente:** YouTube OAuth, integrazione automatica degli eventi YouTube, trigger ASS, switching remoto, miniature degli eventi YouTube, multi-organizzazione e permessi per singola regia, passkey,
invio email automatico, servizio Windows a utente disconnesso,
internazionalizzazione completa. Queste funzionalità appartengono alle milestone
successive; la 0.3 può programmare l’avvio e lo stop dell’encoder OBS ma non gestisce gli eventi YouTube.

## Aggiornamento

[Guida per aggiornare alla 0.3.0 preservando configurazioni e associazioni](docs/AGGIORNAMENTO_0.3.0.md).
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
