# Piano collaudo 0.2.1

## Automatico (GitHub Actions)
- Lint di tutti i file PHP.
- Test unitari `php tests/security_test.php`: codifica Base32, vettori RFC
  6238 SHA1, one-time, cifratura/alterazione, password, soglie heartbeat,
  escaping HTML.
- `tests/integration.py` con MySQL nuovo, PHP server di loopback e router
  solo CI: setup, TOTP, recovery, CSRF, pairing, replay, heartbeat, revoca.
  Il router CI simula la variabile HTTPS: non esegue TLS reale. Non deployarlo.
- Test mock OBS WebSocket con server locale e test telemetria/coda HTTP.
- Dotnet publish self-contained x64 + compilazione Inno Setup.
- Gli artefatti devono essere scaricati solo dopo una run CI verde.
- I test automatici richiedono ambienti con i runtime indicati; il codice
  consegnato non certifica che i test siano già stati eseguiti.

## Checklist su Aruba e Windows

| Caso | Risultato atteso | Esito |
|---|---|---|
| HTTPS, URL HTTP | HTTPS valido; HTTP respinto | da eseguire |
| Directory privata | schema.sql, config.example.php, listing inaccessibili | da eseguire |
| Wizard nuovo | prova FTP monouso, DB verificato, config 0600; seconda installazione negata | da eseguire |
| Setup | schema creato e primo utente; reinstallazione negata | da eseguire |
| QR TOTP | scansione con app, codice funzionante, fallback manuale | da eseguire |
| TOTP | password da sola non basta; codice accettato una volta | da eseguire |
| Recovery | stesso codice non riutilizzabile | da eseguire |
| Credenziali errate ripetute | rate limit / 429 | da eseguire |
| Setup disabilitato | 404 | da eseguire |
| Due PC | due codici e due postazioni distinte | da eseguire |
| Codice riutilizzato | 401, nessuna nuova regia | da eseguire |
| Codice scaduto/annullato | 401 | da eseguire |
| Avvio automatico | login Windows apre agent associato; opzione disabilitata lo impedisce | da eseguire |
| Tray | minimizza/chiudi in tray conserva heartbeat; Esci ferma processo | da eseguire |
| Aggiornamento 0.1.0 | config, MFA, agent.dat, righe DB invariati | da eseguire |
| Agent riavviato | stessa regia, senza ripairing | da eseguire |
| Cavo/rete scollegata | stato ritardo/offline, retry progressivo | da eseguire |
| Rete ripristinata | online automaticamente | da eseguire |
| Revoca dalla dashboard | nuovi heartbeat rifiutati | da eseguire |
| Scollega locale | richiesta nuova associazione; revoca remota separata | da eseguire |
| Revoca durante heartbeat | dopo revoca nessun refresh accettato | da eseguire |
| Sessione inattiva | scade dopo 30 min anche se refresh automatico | da eseguire |
| Dashboard | ora Europe/Rome, stati e registro coerenti | da eseguire |
| Nessun OBS configurato | stato non configurato, comandi disabilitati | da eseguire |
| OBS configurato | vedi checklist GESTIONE_OBS.md, controllo locale e remoto | da eseguire |
| Build Windows | exe e setup avviati come utente standard | da eseguire |

Se i test passano, congelare il tag v0.2.1-alpha e aprire la milestone
del palinsesto e della schedulazione.

Eseguire anche la checklist in TELEMETRIA_OBS.md.

## Risorse tecniche
- .NET publish self-contained: https://learn.microsoft.com/dotnet/core/deploying/
- Il capitolato StreamControl v0.2 rimane la specifica di progetto.
