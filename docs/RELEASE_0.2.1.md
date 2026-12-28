# 0.2.1 Alpha — profili, raccolte e telemetria

- Completa la configurazione OBS prima del palinsesto.
- Cataloghi OBS in sola lettura (nomi); selezione profilo/raccolta esistente
  in locale e dalla webapp, solo a output fermi, con ulteriore consenso
  locale per il cambio remoto, verifica del nome attivo.
- Telemetria OBS e rete della singola scheda, riepilogo dashboard, dettaglio
  completo, campioni scaduti oscurati e indicatori locali di flusso.
- Schema additivo, compatibilità agent 0.2.0 e 0.1.x,
  negoziazione facoltativa dei dettagli dell'heartbeat.
- Limiti: nessun editor interno dei parametri OBS, nessun accesso alle
  stream key, nessuno storico telemetrico o speed test, niente scheduler
  o API YouTube. Conservazione dell'ultimo campione per macchina.
- Preparazione locale: verifiche strutturali di sorgenti e ZIP, test
  JavaScript QR; PHP/MySQL e .NET non disponibili. Workflow esteso ai
  test di migrazione da 0.2.0, selezione cataloghi, rate e mock OBS.
  Eseguire CI prima di installare e collaudo reale su OBS di prova.
