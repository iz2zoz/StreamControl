# StreamControl 0.4.1 Alpha (webapp)

## Eventi singoli con link anticipato

- Eventi singoli: creazione broadcast subito su richiesta o al prossimo
  passaggio cron, fino a 366 giorni prima secondo i limiti del palinsesto.
- Ricorrenze: invariato l'orizzonte di creazione di 14 giorni.
- Il palinsesto si sposta alla data dell'evento appena salvato. Pulsante
  Crea / aggiorna link ora specifico per l'evento singolo e Copia link per
  broadcast preparati. Distinzione della visibilità.
- La creazione anticipata non autorizza OBS: il binding prudenziale
  entro un'ora dalla preparazione e la verifica dell'ingest restano invariati.
- Nessuna nuova creazione dopo un esito ambiguo, nessun cambiamento dell'ID
  pubblicato per le normali modifiche titolo/orari.
- Cron Aruba ogni 10 minuti, compatibile con il worker; per molti eventi
  ravvicinati controllare la coda e usare il comando manuale se necessario.

## Aggiornamento 0.4.0 → 0.4.1

Backup di webapp e DB, sovrascrivere i file distribuiti della webapp, senza
toccare private/config.php. Non occorrono nuovo setup, migrazioni DB,
modifiche al cron o reinstallazione agent: la sua versione resta 0.4.0.
Il sorgente completo contiene la versione agent esistente.

## Collaudo

Test CI aggiunti per eventi singoli a 90 e 120 giorni, creazione mirata,
ricorrenza oltre 14 giorni lasciata in coda, ID persistente e assenza di
autorizzazione OBS anticipata. Verificare anche la visibilità reale del
link prima del binding su YouTube Studio; il mock non attesta che una pagina
watch pubblica sia accessibile senza binding.
