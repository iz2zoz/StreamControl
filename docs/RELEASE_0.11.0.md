# StreamControl 0.11.0 alpha — storico e statistiche

## Aggiornamento

1. Eseguire il backup del database e dei file personalizzati. Caricare il pacchetto webapp come negli aggiornamenti precedenti, conservando `private/config.php`, miniature e personalizzazioni (sfondi, logo, CSS).
2. Accedere come amministratore e aprire **Storico**. Le tre nuove tabelle `sc_report_settings`, `sc_report_sessions` e `sc_report_track` sono create automaticamente anche al primo heartbeat OBS autenticato o al passaggio cron; nessuna modifica alle tabelle operative e nessuna nuova configurazione del database. Servono i normali permessi CREATE/SELECT/INSERT/UPDATE/DELETE.
3. Il protocollo HTTP dell'agent non cambia. Le macchine 0.10.2 iniziano già a fornire dati alle nuove statistiche dopo l'aggiornamento della webapp, senza reinstallazione; nessuna telemetria storica può essere recuperata prima della raccolta. Gli esiti e i comandi già presenti sono invece consultabili.
4. Caricare i sorgenti completi, inclusa `.github`, su GitHub e attendere CI verde. La versione dell'agent è 0.11.0 (Windows x64; nessuna nuova logica OBS locale). Pubblicare con il workflow **Publish signed Windows release** e usare la stessa chiave pubblica/privata già configurata. Aggiornare le regie di test dalla pagina Aggiornamenti quando OBS è chiuso e il palinsesto è sicuro.
5. Il cron già configurato per `youtube_worker.php` esegue anche la manutenzione dello storico. Non occorre aggiungerne uno. Il campo JSON `reports` riporta il conteggio delle sessioni chiuse come incerte e degli aggregati scaduti eliminati. Un errore reporting viene registrato separatamente e non modifica il controllo OBS o lo scheduler.

## Funzioni

- **Palinsesto ed esiti**: eventi già registrati (inclusi annullati/futuri, filtrabili) con orari nominali, anticipo/posticipo encoder, verifiche start/stop, relativo esito dell'ultima revisione, override registrati, titolo del canale e video YouTube collegato. "Start e stop verificati" riguarda lo scheduler; anche uno stop "già fermo" non indica il momento effettivo di interruzione. Un esito mancante non è un esito negativo.
- **Sessioni OBS**: osservazioni attive streaming/riconnessione, incluse dirette manuali non associate al palinsesto. Prima/ultima osservazione, stima di avvio dall'outputDuration OBS, fine osservata o incerta, tempo osservato, bitrate medio/min/max, congestione media/max, frame persi/totali rilevati in intervalli di contatori validi, riconnessioni osservate. Se esiste un unico start scheduler verificato e temporalmente compatibile sulla medesima regia, mostra l'evento e il canale associato. L'associazione è dedotta dai dati, non prova del video effettivamente pubblicato. Una fine osservata oltre 60 secondi prima dello stop previsto è marcata anticipata (può essere un intervento voluto).
- **Interventi**: storico dei comandi OBS ricevuti dalla dashboard (scene, transizioni, sorgenti, audio, output...), richieste override e variazioni di stato override comunicate dall'agent. Le azioni eseguite direttamente in OBS, Advanced Scene Switcher o Companion non sono ricostruite. L'ora della richiesta non equivale al momento di esecuzione.
- Filtri per intervallo locale (massimo 730 giorni), regia anche revocata, canale e stato, secondo la vista. Riepilogo per regia/canale e metriche su tutti i risultati filtrati, non solo la pagina. Paginazione 100 righe, fino a 100 gruppi nel riepilogo. CSV UTF-8 BOM con separatore punto e virgola, decimali con virgola, fuso esplicito, protezione delle celle testuali da formule; massimo 10.000 righe per esportazione (ridurre il periodo se necessario).
- Regie, sessioni e report consultabili dagli utenti autenticati, anche sola lettura. Solo admin può modificare conservazione o avviare pulizia, con CSRF e verifica ruolo.

## Raccolta e limiti

Il collector usa il heartbeat OBS già autenticato, dopo il commit del normale
controllo, in una transazione separata e con attesa lock limitata. In caso di
errore del collector non annulla il controllo già confermato. Nessun comando
o nuovo traffico verso OBS/YouTube, nessun accesso alle chiavi.
Ogni sessione ha una sola riga di aggregati: nessuna immagine né payload OBS
storico. L'aggiornamento del tempo di osservazione segue il heartbeat, mentre
gli aggregati prendono al massimo un campione ogni 30 s. Le medie sono
aritmetiche sui campioni disponibili; un dato mancante non è zero. I frame
persi sono differenze dei contatori cumulativi OBS su intervalli validi,
non una somma dei contatori assoluti o dei delta già campionati dall'agent.
Reset, coppie incoerenti e dati assenti non generano valori fittizi.

Dopo oltre 90 s senza osservazioni attive la fine è incerta, non si presume
che la trasmissione sia terminata. Una discontinuità della durata OBS può
indicare un nuovo avvio. Il ritorno dopo un buco può costituire un nuovo
segmento della stessa diretta. "Tempo osservato" è l'intervallo tra prima
e ultima osservazione del segmento, non il tempo effettivo di visione.
I campioni mancanti e le brevi anomalie tra heartbeat non sono recuperabili.
Sono quindi **stime operative dell'encoder**, non statistiche di spettatori
o verifica end-to-end di ricezione YouTube.

Conservazione degli aggregati conclusi: 180 giorni predefiniti, modificabile
a 30/90/180/365/730 giorni. La manutenzione chiude e rimuove al massimo 500
righe per tipo a ogni passaggio, secondo la policy salvata. Gli eventi e i
registri operativi originali non vengono eliminati. "Esegui pulizia" è
un'alternativa amministrativa al cron, non una cancellazione indiscriminata.

## Collaudo proposto sulle due regie di test

- Aprire Storico prima di aggiornare gli agent; controllare gli eventi
  esistenti, i comandi e i filtri.
- Avviare una live privata/non in elenco da OBS, lasciarla attiva almeno 2
  minuti, terminare. In Sessioni OBS verificare campioni, bitrate, durata
  osservata e fine. Le eventuali lacune vanno indicate come tali.
- Ripetere con evento pianificato e modello YouTube e verificare associazione,
  esiti start/stop e link; provare un override e la relativa traccia.
- Simulare la sola perdita di heartbeat su una macchina di prova fuori
  produzione, controllare che la fine diventi non confermata (non
  interrompere una celebrazione reale). Ripristinare la connessione.
- Esportare i CSV con filtri e aprirli in Excel. Verificare che un utente
  viewer non possa modificare la conservazione.
- Controllare il cron nel pannello Aruba e l'ultima pulizia. Mantenere
  l'aggiornamento automatico degli agent disabilitato finché i test non
  sono conclusi.

CI: unit test PHP dei filtri, reset contatori, reconnect, CSV e DST;
test database MySQL/MariaDB di migrazione, aggregazione/deduplicazione,
associazione e pulizia; test HTTP di autorizzazione, compatibilità, pagina e CSV.
