# Protocollo REST 0.2 (bozza)

Base URL HTTPS configurato dall'amministratore. Endpoint
`/api.php?action=pair` e `/api.php?action=heartbeat`, metodo POST,
Content-Type application/json, payload massimo 4096 byte.
Tutti i campi temporali dell'API in UTC ISO 8601. Nessuna sessione browser
o cookie richiesti all'agent. Nessun segreto deve essere inserito nell'URL.

## Pair
Richiesta (valori illustrativi, codice reale 64 caratteri esadecimali):
```json
{"pairing_code":"<codice monouso>","hostname":"REGIA-TEST","agent_version":"0.1.1"}
```
Risposta 201:
```json
{"agent_id":"<32 hex>","label":"Regia test","token":"<64 hex>","heartbeat_seconds":30,"server_utc":"2026-12-23T12:00:00Z"}
```
Il codice è consumato in transazione insieme alla creazione dell'agent,
mai riutilizzabile. Token mostrato solo in questa risposta; nel DB
si conserva SHA-256 del token. Credenziale individuale e revocabile.

## Heartbeat
Header `X-StreamControl-Token: <64 hex>` (header dedicato per non dipendere
dal pass-through Apache di Authorization). Il client non segue redirect
e verifica il certificato TLS normalmente.
```json
{"agent_id":"<32 hex>","hostname":"REGIA-TEST","agent_version":"0.1.1"}
```
Risposta 200:
```json
{"agent_id":"<32 hex>","label":"Regia test","heartbeat_seconds":30,"server_utc":"2026-12-23T12:00:30Z"}
```
Il server registra il suo orario reale, non si fida dell'orologio del client.
La dashboard classifica online ≤75 s, in ritardo 76–180 s, offline >180 s.
La revoca è persistente e ha priorità sullo stato temporale.

Errori: 400 richiesta invalida, 401 credenziale/codice non valido o revocato,
403 HTTPS richiesto, 404 azione inesistente, 405 metodo, 413 corpo eccessivo,
415 formato, 429 limite tentativi, 500 errore interno, 503 non configurato.
L'agent non ripete heartbeat su 401; errori temporanei hanno retry 60–300 s.
## Estensione heartbeat OBS (opzionale, 0.2.0)
L'agent può includere `obs` con `state` (unconfigured, closed, ready,
streaming, reconnecting, unreachable, blocked, busy), `recording`,
`safe_to_close`, `remote_enabled` (booleani). Nessuna credenziale OBS.
Con flag remoto vero l'intervallo restituito è 10 s. Risposta con
`obs_protocol: 1` e `obs_command: null` oppure
`{"id":"<32 hex>","action":"start_stream"}`. Azioni consentite:
open, close, start_stream, stop_stream. Consegna al massimo una volta,
scadenza 60 s prima della consegna. Il server ricontrolla ruolo,
versione credenziale, opt-in e snapshot; il client ricontrolla OBS localmente.
Nell'heartbeat successivo `obs_result`: id, outcome (success, rejected,
uncertain), result_code (enum). Il server conferma con `obs_result_ack`.
Il risultato può essere ritrasmesso, l'azione no. Un agent pre-0.2 può
continuare a inviare il payload heartbeat originale. Nessun palinsesto.

## Estensione facoltativa dettagli (0.2.1)
Heartbeat restituisce obs_details_version=1. Un client compatibile invia
obs_details con selection_enabled (bool), profile/collection (nomi o null),
profiles/collections (liste, max 32, singolo nome max 128 byte UTF-8), nic
(nome o null), up_kbps/down_kbps/stream_kbps (kb/s), stream_seconds,
congestion_pct, stream_skipped, stream_frames, stream_skipped_delta,
cpu_pct, memory_mb, fps, render_ms, render_skipped, encode_skipped
(valori numerici non negativi o null). Limite heartbeat 65536 byte;
pairing resta 4096 byte. Il server conserva soltanto i campi consentiti
e il campione più recente. Nessun token/indirizzo ingest o counter grezzo.
Comandi set_profile e set_collection includono target (nome catalogo),
salvato separatamente nella coda e verificato alla consegna e in locale.
Nessun cambio senza opt-in aggiuntivo, dati freschi e output fermi.
Un heartbeat precedente senza dettagli rimuove il catalogo/telemetria
precedente; i vecchi client continuano a usare i quattro comandi originali.

## Estensioni 0.2.2

Nell'heartbeat opzionale `obs_catalog`: oggetto con `profiles` e `collections`,
ciascuno null o {names: string[], observed_utc: ISO 8601 UTC}. Se l'elenco live
è inviato in obs_details, il corrispondente elenco memorizzato non viene duplicato.
Il catalogo persistente non abilita mai le azioni immediate. `multiview_enabled`
è il consenso locale. La risposta contiene `multiview_active` (bool).

`POST api.php?action=multiview` — JSON, stesso header token dell'heartbeat.
Corpo: agent_id e frame (state ok/closed/unavailable, program_name,
program_jpeg, preview_state ok/off/unavailable, preview_name, preview_jpeg).
JPEG base64 senza prefisso, massimo 60 KiB binari ciascuno, 320 px di larghezza
massima. Campi sconosciuti scartati. Risposta {active: bool}. Non aggiorna
heartbeat, non impartisce comandi, rifiuta credenziali revocate. Invio solo
con consenso locale e richiesta di visione recente.

`POST multiview_data.php`: sessione autenticata e CSRF form, rinnova la
richiesta di visione per 16 s, restituisce esclusivamente regie non revocate,
con miniature recenti. Il polling non estende la durata della sessione.

## Scheduler 0.3.0

`POST schedule_api.php`: JSON via HTTPS, header X-StreamControl-Token.
Corpo: agent_id, revision (-1 per bootstrap), day (giorno UTC numerico),
enabled (consenso nuovi avvii), results (max 96 terminali: event_id, revision,
phase prepare/start/stop/close, outcome ok/failed/skipped/uncertain, code
allowlist, at epoch UTC). Nessun dettaglio credenziali OBS.
Risposta: agent_id, revision, day, server_at, lease_until (server_at + 86400),
events (null se revision e giorno coincidono; altrimenti array completo per
la regia, con id/ revision / title / profile / collection / start_at / end_at /
prepare_at / stream_at / stop_at / close_at / close_obs / canceled),
accepted (chiavi evento:revisione:fase). Tutti gli orari sono epoch UTC.
Il client applica snapshot e ack in una transazione SQLite e le revisioni
confermate sono visibili al server al sync successivo. Lo stop di un evento
già iniziato rimane vincolato alla revisione originale. Nessun comando
arbitrario ricevuto attraverso questo endpoint.
