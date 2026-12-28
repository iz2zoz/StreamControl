# StreamControl 0.4.0 alpha — YouTube

- OAuth server-side multicanale, client e refresh token cifrati, state e PKCE.
- Inventario chiavi riutilizzabili, playlist e stato/health.
- Modelli immutabili (titolo, descrizione, privacy, bambini, DVR, miniatura,
  playlist, replay non in elenco, abbinamento regia/profilo).
- Palinsesto comune: singole occorrenze, ricorrenze, modifica e annullamento
  con coda persistente per YouTube; nessun avvio locale prima del bind verificato.
- Worker CLI o HTTPS autenticato; orizzonte 14 giorni, bind prudenziale
  nell'ultima ora, verifica di chiave libera, recupero esiti ambigui.
- Agent: eventi in attesa visualizzati senza poter essere eseguiti.
- Migrazione additiva; configurazione, utenti e credenziali preservati.
- Test unitari, integrazione MySQL e transport mock in CI. Non sono test
  contro un vero account YouTube. Compilazione/esecuzione CI e collaudo
  reale a carico del gestore prima della produzione.

[Vedi aggiornamento](AGGIORNAMENTO_0.4.0.md) · [Guida YouTube](YOUTUBE.md).
