# StreamControl 0.3.0 Alpha — aggiornamento da 0.2.2

1. Esegui backup del database, dei file Web e di `private/config.php`.
   Non rigenerare app_key, non ricreare gli utenti e non riaprire il setup.
2. Sostituisci i sorgenti nel repository GitHub (inclusa la cartella nascosta
   `.github`). Attendi le Actions verdi. Gli artifact e l'installer sono 0.3.0.
3. Carica `webapp/public` e `webapp/private` sulle rispettive cartelle Aruba,
   sovrascrivendo soltanto i file distribuiti. Conserva config.php e .htaccess.
4. Apri la dashboard. Le tre tabelle additive sc_schedule_state, sc_schedule_events
   e sc_schedule_results sono create automaticamente (permesso CREATE TABLE).
   Utenti, associazioni, cataloghi, impostazioni, telemetria e storico restano.
5. Termina davvero il vecchio agent dalla tray, installa la 0.3.0 come stesso
   utente Windows o sostituisci tutta la cartella portabile, incluse le librerie
   SQLite. Non cancellare %LOCALAPPDATA%\StreamControl. Non serve riassociare.
6. Apri OBS una volta per popolare i cataloghi. Apri Palinsesto nella webapp,
   seleziona la regia, crea un evento di prova con profilo e raccolta espliciti.
7. Nella scheda Palinsesto dell'agent, sincronizza; il consenso AUTO è inizialmente
   disattivato. Dopo aver verificato il piano, premi Abilita automazione.
8. Collauda su una destinazione privata/non in elenco, senza pubblico:
   lascia l'agent attivo e Windows in sessione, senza sospensione del PC.

## Esempio

Evento 18:00–19:00, anticipo preparazione 10 min, anticipo start 1 min,
ritardo stop 1 min, chiusura 2 min dopo stop:
- 17:50: se OBS non è aperto, avvio; verifica output fermi, profilo e raccolta.
- 17:59: verifica configurazione e stato locali; avvio streaming.
- 19:01: stop se lo streaming appartiene al piano.
- 19:03: chiusura ordinaria se selezionata **e** OBS è stato aperto dallo
  scheduler per l'evento **e** tutti gli output sono fermi.

Questi orari non comportano trigger scene; Advanced Scene Switcher resta
responsabile delle sigle, dei tappi, del passaggio sorgente e della produzione.
Non viene creata o conclusa direttamente alcuna risorsa YouTube.

## Regole di progettazione

- Eventi singoli e ricorrenti giornalieri, settimanali (giorni scelti) o mensili
  (stesso numero del giorno; mesi senza quel giorno saltati), materializzati fino
  alla data finale indicata (massimo 180 giorni di intervallo e un anno in
  anticipo). Le occorrenze hanno ID stabili e revisioni. Modifica singola;
  annullamento singolo o da questa alle successive future modificabili.
- Fuso IANA della webapp, UTC a livello API/database. Le ore inesistenti o
  ambigue nei cambi DST sono rifiutate: correggere l'orario. La durata è
  minuti effettivi trascorsi.
- Conflitti bloccanti nella stessa regia sulla finestra completa, con 1 minuto
  aggiuntivo dopo la chiusura. Si serializzano le modifiche della stessa regia.
  Non si controllano ancora stream key/canali condivisi fra regie diverse:
  questa validazione appartiene all'integrazione YouTube.
- Le modifiche centrali si bloccano da 5 minuti prima della preparazione.
  La macchina deve aver confermato la revisione; la UI segnala lo stato.
  Una regia offline può eseguire il piano precedente; per annullamenti urgenti
  bisogna intervenire localmente (pausa / salto / controllo manuale).
- L'agent scarica circa 30 giorni futuri e 2 giorni recenti, aggiorna ogni
  30 s su HTTPS (con conferma rapida dopo un nuovo snapshot), e conserva
  SQLite in %LOCALAPPDATA%\StreamControl\scheduler-<identità>.sqlite.
  Il DB è separato per server/agent; non contiene password o stream key.
  L'orologio deve essere allineato al server entro circa 5 s; configurare NTP.
  Salti dell'orologio sospendono l'esecuzione fino alla verifica.
- Il timer locale ha passo nominale 1 s, non dipende dal browser o dal cron
  Aruba. Le azioni già sincronizzate possono partire senza centrale per max
  24 ore dall'ultimo sync riuscito con orologio verificato. Dopo la scadenza
  non iniziano nuove dirette. Stop/chiusura già spettanti a uno streaming avviato
  e identificato possono essere eseguiti anche se il consenso ai nuovi avvii o
  la lease sono scaduti. La perdita del clock verificato sospende anche queste
  azioni: controllare OBS manualmente.
- Finestre di recupero: preparazione max 120 s e comunque prima dello start;
  start max 60 s e prima dello stop; stop max 300 s; chiusura max 120 s.
  L'operazione non viene automaticamente ripetuta se incerta. In caso di
  crash con fase registrata come "running", dopo il reboot è "uncertain";
  non si presume uno start concluso. Su esito incerto verificare manualmente.
- Sono salvati prima dell'azione lo stato running e dopo l'esito; gli esiti
  terminali sono ritrasmessi fino alla conferma. Stop usa l'identità PID/
  istante di creazione del processo e l'istante di avvio stimato da
  outputDuration OBS. È un controllo prudenziale, non un identificativo
  univoco di sessione fornito da OBS; azioni esterne rapidissime o cambi di
  durata in riconnessione possono rendere l'identificazione incerta.
  In tal caso non viene inviato uno stop automatico. Mai kill di OBS.
- Se OBS era già in streaming, la preparazione e lo start sono rifiutati.
  Se era già aperto ma fermo, lo si può configurare e usare; non verrà
  chiuso dallo scheduler. Se configurazione/stato cambiano prima dello start
  la fase è rifiutata. Un profilo e raccolta devono esistere nel catalogo e
  vengono ricontrollati live. L'agent non verifica il vero canale YouTube.
- Modalità locale: **Abilita automazione**, **Sospendi nuovi avvii** (lascia
  terminare l'evento già avviato se identificabile), **Salta evento
  selezionato** (non interrompe dirette; vale anche su modifica di revisione),
  **Prendi controllo manuale** (annulla le fasi residue, inclusi stop e
  chiusura, senza interrompere il flusso). Per sicurezza i comandi manuali
  dell'agent e della dashboard sono bloccati durante la riserva; il passaggio
  a manuale libera la macchina. I controlli esterni come Companion non sono
  intercettati: evitare cambiamenti in conflitto con l'automazione.
- L'agent deve essere in esecuzione e OBS nella stessa sessione interattiva
  Windows. Non è un servizio Session 0 e non accende il PC. Se si termina
  l'agent lo scheduler non funziona finché non viene riavviato.

## Collaudo

1. Compila in GitHub Actions e verifica tutti i test.
2. Crea un evento con almeno 5 minuti tra adesso e la preparazione e almeno
   2 minuti tra preparazione e start. Verifica gli orari nella webapp e agent.
3. Prova sovrapposizione di due eventi sulla stessa regia e verifica rifiuto.
4. Prova una ricorrenza settimanale con due giorni e annullamento singolo.
5. Prova con OBS chiuso e una destinazione di streaming privata:
   verifica tutte e quattro le fasi, poi prova con OBS già aperto (non chiude).
6. Simula perdita della connessione alla centrale, lasciando disponibile il
   collegamento alla destinazione di prova: il timer locale deve funzionare.
7. Testa riavvio agent prima dello start e durante streaming; una fase già
   registrata non deve essere duplicata, uno start incerto non viene adottato.
8. Testa stream avviato manualmente prima dello start programmato; verificare
   che lo scheduler non lo fermi. Testa pausa/salto e passaggio manuale.
9. Riconnetti la centrale: verifica l'esito e la conferma di revisione.

Non ancora presenti: editing massivo della serie (oltre al cancel futuro),
prolungamento live con ripianificazione, trigger vendor Advanced Scene
Switcher, switching remoto, OAuth/provisioning YouTube, miniature editoriali,
template avanzati, conflitti tra destinazioni diverse, servizio Windows e
notifiche. Sono milestone successive.
