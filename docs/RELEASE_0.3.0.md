# 0.3.0 alpha — Scheduler OBS

- Palinsesto centrale unificato / per regia, filtro giorno, 7 giorni, 30 giorni.
- Editor con profilo/raccolta espliciti, durata, quattro orari operativi,
  chiusura opzionale, ricorrenze a fine definita, modifiche singole e annullamento.
- Conflitti sulla finestra di occupazione, gestione UTC e cambio ora legale.
- Agent: terza scheda Palinsesto, motore locale a passo nominale 1 s, cache SQLite
  transazionale per regia, outbox terminale idempotente, consenso locale,
  sospensione, salto e controllo manuale.
- API schedule_api.php separata; revisione per regia, snapshot fino a 30 giorni,
  conferma della revisione; lease di 24 ore per nuovi avvii offline.
- Controlli di proprietà dello streaming e dell'istanza OBS; nessun reinvio
  automatico dopo esito incerto. Esiti nel palinsesto e prossimi eventi
  nel riepilogo regie.

Vedi AGGIORNAMENTO_0.3.0.md. Alpha: prima dell'uso operativo sono richiesti
build WPF, test PHP/MySQL in GitHub Actions e collaudo con OBS reale.
