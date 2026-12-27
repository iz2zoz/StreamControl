# Gestione OBS — StreamControl 0.2.2 alpha

Per cataloghi, cambio profilo/raccolta e telemetria estesa vedi TELEMETRIA_OBS.md.

## Prerequisiti e configurazione

- OBS Studio 28 o superiore (WebSocket 5.x integrato); installazione standard
  Windows x64, un solo processo obs64.exe, stesso utente/sessione dell'agent.
- Apri OBS manualmente, Strumenti → Impostazioni server WebSocket.
  Abilita il server, mantieni l'autenticazione e annota porta e password:
  4455 è il valore usuale. Non modificare la password di streaming YouTube.
- Non aprire la porta WebSocket sul router; l'agent si collega solo a
  ws://127.0.0.1:porta. Limita l'accesso di rete al server OBS con Windows
  Firewall se non è usato da altri controller LAN. StreamControl non cambia
  firewall, parametri interni dei profili, scene o stream key; la 0.2.1 può
  selezionare profili e raccolte esistenti su richiesta.
- Nell'agent, pannello Controllo OBS → Configurazione OBS, seleziona
  obs64.exe (normalmente C:\Program Files\obs-studio\bin\64bit\obs64.exe),
  porta e password. Salva. La configurazione è memorizzata in obs.dat tramite
  DPAPI CurrentUser; non viene inviata alla webapp.
- Con OBS aperto e connesso, lo stato deve risultare Pronto. Con OBS chiuso,
  l'agent può aprirlo senza argomenti o cambi di profilo. Se il WebSocket
  non risponde, verifica porta, autenticazione, firewall e sessione Windows.
- Il controllo locale non richiede l'associazione o la connessione Aruba.
  Per i comandi remoti abilita esplicitamente «Consenti il controllo OBS
  dalla dashboard centrale» e salva. Il tasto Disattiva controllo remoto
  ritira il consenso a nuove operazioni, anche quando si stanno modificando i
  parametri. Un comando già in esecuzione non può essere ritirato.

## Quattro comandi
- **Apri OBS**: avvia soltanto l'eseguibile configurato, nella directory
  dell'eseguibile, senza avviare intenzionalmente lo streaming.
- **Avvia streaming**: invia StartStream; verifica GetStreamStatus.
- **Termina streaming**: invia StopStream; verifica che sia terminato.
- **Chiudi OBS**: verifica stream/registrazione e gli output riportati da
  GetOutputList. In presenza di output attivi o non verificabili rifiuta.
  Richiede la finestra principale di OBS e chiede una chiusura normale.
  Non forza l'uscita e non ignora eventuali dialoghi OBS.

Non opera su processi ambigui (più istanze, eseguibile diverso, sessione
Windows diversa, accesso non consentito). OBS elevato può non essere
gestibile da un agent senza privilegi. Non elevare automaticamente l'agent.
Un plugin che non espone il proprio output all'API può richiedere
verifiche specifiche. OBS e Advanced Scene Switcher possono reagire
contemporaneamente; non c'è ancora coordinamento delle macro o delle scene.
L'applicazione resta aperta quando si chiude l'agent.

## Dashboard

La colonna OBS/streaming è indipendente dallo stato heartbeat. Clicca sullo
stato della regia per visualizzare streaming, registrazione, consenso remoto,
ultimo rilevamento e storico comandi. Solo amministratori/operatori possono
accodare comandi; consultazione è in sola lettura. Il polling agente è ogni
10 s con telemetria estesa o controllo remoto abilitato, 30 s altrimenti; OBS è osservato in
locale ogni 5 s nominali. Stato non aggiornato dopo 35 s.

Un comando in coda scade dopo 60 s se non consegnato. Il server lo consegna
una sola volta e non lo reinvia se l'HTTP si interrompe. È annullabile solo
prima della consegna. L'agent verifica in locale le condizioni prima di agire
e prova a confermare il risultato entro 40 s. Il risultato viene riportato
nel successivo heartbeat (ritrasmissione del solo esito, non dell'azione).
Un esito non ricevuto dopo 120 s è da verificare manualmente; non implica
che il comando non sia stato eseguito. Dopo verifica si può accodare un
nuovo comando. Gli stati si riferiscono all'encoder, non indicano che YouTube
abbia avviato o terminato l'evento.

## Collaudo su regia di prova
1. Avvia/chiudi OBS dall'agent. Verifica stato WebSocket e configurazione.
2. Configura una destinazione di streaming di prova privata/non in elenco.
   Avvia e ferma lo streaming localmente. Controlla che la chiusura sia
   bloccata durante streaming, registrazione, replay buffer o altri output.
3. Verifica dalla webapp lo stato. Con consenso remoto spento, i pulsanti
   devono essere indisponibili. Abilitalo e prova i quattro comandi.
4. Annulla un comando prima della consegna, disabilita il consenso, scollega
   la rete dopo la consegna; verifica che nessun comando venga reinviato.
5. Verifica account in consultazione, operatore e amministratore; controlla
   anche la revoca agent e il comportamento con due istanze OBS.
6. Prova il funzionamento di Advanced Scene Switcher con le tue macro su una
   diretta di test. Non vi è ancora un trigger esplicito per sigla/tappo.

## Prossime milestone
Palinsesto e scheduling locale, sincronizzazione delle operazioni,
gestione eventi YouTube (OAuth, titolo, descrizione, miniatura, playlist),
gestione del pre-roll/post-roll tramite le macro OBS, recovery e gestione
conflitti. Nessuna schedulazione automatica in 0.2.2.

Per le schede dell’agent, la cache offline e la Multiview, vedi [AGGIORNAMENTO_0.2.2.md](AGGIORNAMENTO_0.2.2.md).
