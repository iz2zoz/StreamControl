# StreamControl 0.5.0 Alpha — Regia live

## Aggiornamento dalla 0.4.2

1. Prima di aggiornare, verifica che non ci siano dirette in corso o imminenti.
   Salva copia dei file della webapp, database e dati locali dell'agent.
2. Sovrascrivi i file distribuiti di webapp/public e webapp/private senza
   cancellare private/config.php. La webapp crea automaticamente due tabelle
   aggiuntive per il contesto dei comandi e l'interesse temporaneo per le
   miniature della singola regia. L'utente MySQL deve avere permesso CREATE.
   Nessun reset di account/MFA, OAuth, chiavi cron, regie o palinsesto.
3. Chiudi l'agent anche dall'area di notifica, compila il sorgente tramite
   GitHub Actions e installa StreamControl-Agent-0.5.0-win-x64-setup.exe.
   In alternativa sostituisci i file portabili a processo fermo. Esegui
   l'agent con lo stesso account Windows e mantieni i dati in
   %LOCALAPPDATA%\StreamControl; non serve una nuova associazione.
4. Controlla la versione 0.5.0 in webapp e nella postazione.
   Gli agent precedenti continuano a usare i comandi e il palinsesto
   esistenti; non possono eseguire il nuovo switching.

## Configurazione e utilizzo

- In OBS abilita WebSocket 5.x con autenticazione. Non esporre la porta a Internet.
- Nell'agent, Setup → Configurazione OBS, abilita il controllo remoto generale,
  poi **Consenti switching remoto anche durante le dirette**. Salva e conferma
  il nuovo consenso. L'opzione parte disabilitata anche dopo un aggiornamento.
- Abilita separatamente Multiview se desideri Program e Preview in JPEG.
- Dalla webapp entra nel menu **Regia live**, oppure dal dettaglio OBS o
  Multiview, e seleziona la postazione.
- In Studio Mode, premi una scena per preparare la Preview. Verifica il
  nome e la miniatura, poi premi **TAKE** e conferma la scena da mandare in Program.
- Senza Studio Mode, il pulsante scena manda direttamente in Program dopo
  conferma. La modalità Studio si imposta in OBS, non viene cambiata dall'app.
- Puoi scegliere una transizione tra quelle esistenti nella raccolta OBS
  e applicarla. La scelta resta impostata globalmente in OBS; eventuali
  override per scena e macro di Advanced Scene Switcher restano validi.
  TAKE usa la transizione corrente e le impostazioni OBS, non emula una T-bar.
- Il risultato viene verificato sullo stato OBS e registrato nello storico.
  I viewer autenticati possono consultare il pannello ma non inviare comandi.

## Convivenza con il palinsesto

Lo switching non apre/chiude OBS, non modifica profilo o raccolta, non
avvia/termina streaming e non modifica il journal dello scheduler. Durante
una diretta posseduta dallo scheduler è permesso dopo un avvio verificato,
soltanto con streaming ancora attivo e fuori dalla finestra di 20 secondi
prima della fase successiva. Le altre operazioni manuali restano bloccate.
Non occorre prendere il controllo manuale del palinsesto per un contributo RVM.

Advanced Scene Switcher resta attivo. Un cambio del contesto prima della
consegna o del comando locale provoca un rifiuto; una macro può ancora
cambiare una scena subito dopo il comando. I controlli OBS non costituiscono
una transazione atomica con plugin e operatori esterni: evitare macro in
conflitto nei momenti in cui è prevista una commutazione manuale. Un esito
incerto non viene mai ritentato automaticamente.

Alla postazione è possibile disattivare solo lo switching anche durante la
diretta, senza disattivare le fasi pianificate. Un comando già inviato a OBS
non viene annullato retroattivamente.

## Trasporto e limiti

Nessuna nuova porta in ingresso: HTTPS verso la webapp e WebSocket locale.
Quando il pannello è visibile, la regia selezionata ottiene una lease di 16 s
per le miniature e il polling comandi può scendere a 3 s. Il browser aggiorna
ogni 3 s, le immagini ogni circa 4 s; i tempi effettivi dipendono da rete, OBS
e hosting. Un comando non consegnato scade dopo 15 s, con verifica locale
del termine prima dell'azione; un'esecuzione dura al massimo circa 10 s,
poi il risultato può essere incerto. Nessun reinvio automatico.

Il catalogo live è limitato a 64 scene e 32 transizioni con nomi validi
fino a 128 byte; non viene usata una cache per autorizzare il cambio.
Le miniature JPEG sono a 320 pixel e non rappresentano la ricezione YouTube.
La regia live mostra una miniatura solo se il nome scena e la raccolta
corrispondono allo stato corrente, oppure usa la visualizzazione del
vecchio agent senza comandi. Non si modificano fonti, mixer audio, PTZ,
macro, durata transizione o Studio Mode.

Riferimento ufficiale OBS WebSocket 5.x:
https://github.com/obsproject/obs-websocket/blob/master/docs/generated/protocol.md

## Collaudo consigliato

- Controlla che l'agent precedente continui a funzionare con la nuova webapp.
- Aggiorna una postazione di test. Verifica consenso disabilitato/abilitato,
  regia live con e senza condivisione miniature, utente viewer.
- Con due scene di test, verifica Preview e TAKE (Studio Mode), scelta
  transizione e Program diretto (Studio Mode off). Controlla il risultato
  realmente in OBS e nello storico.
- Prova una diretta privata programmata: dopo l'avvio, cambia scena;
  verifica che start/stop/close pianificati restino invariati. Verifica
  sospensione dello switching durante preparazione e vicino allo stop.
- Prova a cambiare Preview in OBS mentre un TAKE remoto è accodato,
  revocare il consenso locale e interrompere la connessione: il comando
  non deve essere ripetuto e il risultato va verificato localmente.
- GitHub Actions include controlli di protocollo WebSocket, guardie
  scheduler, migrazione, ruoli e consegna comandi ripetuta/obsoleta.
  La reale compatibilità con OBS e Advanced Scene Switcher richiede il
  collaudo su Windows; i mock non dimostrano il comportamento di plugin reali.
