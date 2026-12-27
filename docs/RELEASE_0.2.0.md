# 0.2.0 Alpha — prima integrazione OBS

- Conserva tutte le funzionalità account e setup da 0.1.2.
- Agent: configurazione OBS protetta da DPAPI, osservazione locale,
  apertura/chiusura normale, stream start/stop via obs-websocket 5.
- Dashboard: stato OBS, registrazione, consenso locale, controllo per regia,
  storico comandi con esito verificato. Comandi enumerati, TTL, una consegna,
  verifica permessi prima della consegna, nessuna esecuzione arbitraria.
- API compatibile con heartbeat degli agent precedenti.
- Tabelle nuove senza distruzione dei dati.
- Workflow: test HTTP estesi a OBS, test di migrazione, mock WebSocket su
  loopback, build Windows, pacchetti versionati.
- Limitazioni: no palinsesto e scheduler, no API YouTube, no scene switching
  esplicito, non supporta più istanze OBS, nessun servizio a utente disconnesso.
- Nessun test runtime PHP/MySQL/.NET eseguito nell'ambiente locale di
  preparazione. Collaudo CI e Windows/OBS reale obbligatorio prima dell'uso.
