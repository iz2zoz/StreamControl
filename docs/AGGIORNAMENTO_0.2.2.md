# StreamControl 0.2.2 Alpha — aggiornamento da 0.2.1

1. Esegui backup del database, dei file Web e di `private/config.php`.
   Non rigenerare app_key, non ricreare gli utenti e non riaprire il setup.
2. Sostituisci i sorgenti nel repository GitHub (inclusa la cartella nascosta
   `.github`). Attendi le Actions verdi. Gli artifact e l'installer sono 0.2.2.
3. Carica `webapp/public` e `webapp/private` sulle rispettive cartelle Aruba,
   sovrascrivendo soltanto i file distribuiti. Conserva config.php e i file
   .htaccess. Apri la dashboard: il footer deve indicare 0.2.2.
4. Si creano automaticamente tre tabelle additive: sc_obs_catalog,
   sc_multiview_watch, sc_multiview_frames. Non si eliminano utenti,
   credenziali, regie, dati e storico comandi precedenti. L'utente MySQL
   deve mantenere il permesso CREATE TABLE.
5. Termina realmente il vecchio agent dalla tray; installa 0.2.2
   come stesso utente Windows oppure sostituisci tutta la cartella portabile.
   Non cancellare %LOCALAPPDATA%\StreamControl. Le impostazioni e
   l'associazione esistenti vengono conservate. La nuova condivisione
   Multiview è disabilitata per impostazione predefinita.
6. Apri OBS una volta: nella scheda Controllo OBS verifica i profili e le
   raccolte, poi chiudi OBS e riavvia l'agent. Le scelte devono rimanere
   visibili; i pulsanti Applica rimangono disabilitati a OBS chiuso.
   Sul dettaglio regia della webapp verifica il Catalogo memorizzato.
7. Nella scheda Setup, espandi Configurazione OBS, spunta il consenso
   alle miniature e premi Salva e verifica configurazione.
8. Apri Multiview nella webapp: attendi il prossimo heartbeat (circa 10 s)
   e verifica le immagini; attiva/disattiva Studio Mode per provare la
   Preview. Chiudi la pagina, disabilita la condivisione in Setup, verifica
   che le immagini non siano più mostrate. Esegui il collaudo con OBS
   e destinazione streaming di prova.

## Multiview

Le miniature sono screenshot delle scene Program e Preview via OBS WebSocket
5.x, JPEG con larghezza 320 pixel e qualità 45, altezza proporzionale alla
scena. Non sono un video, non includono audio e non rappresentano necessariamente
transizioni, output dell'encoder o quello ricevuto da YouTube. Se non c'è
Studio Mode, Preview è indicata come non disponibile.

L'agent acquisisce ogni 4 secondi, senza sovrapporre richieste di cattura,
solo se il consenso locale è attivo e il server ha una richiesta di visione
recente. Il browser aggiorna ogni 4 secondi quando la scheda è visibile.
L'acquisizione può rallentare in caso di OBS o connessione lenta; non vengono
mostrate immagini con più di 12 secondi di età server. Il primo fotogramma
richiede il prossimo heartbeat. La Web app conserva al massimo l'ultimo
campione di ciascuna regia; non crea uno storico. Con heartbeat successivo
senza osservatori/disabilitato o con la pulizia del successivo accesso alla
Multiview i dati scaduti vengono eliminati. Anche i backup del database
possono contenere il campione presente al momento del backup.

Ruoli admin, operator e viewer autenticati possono vedere tutte le regie
non revocate, come nel resto della piattaforma. La Preview potrebbe mostrare
materiale non ancora pubblico. La condivisione è indipendente dal controllo
remoto. L'agent invia al massimo 60 KiB JPEG per immagine; dimensioni e
contenuti sono validati prima della memorizzazione. Non ci sono porte aggiuntive.

## Catalogo

Il file locale `%LOCALAPPDATA%\StreamControl\obs-catalog.json` contiene
soltanto nomi e timestamp dell'ultimo rilevamento riuscito per profili e
raccolte; niente password, stream key o configurazioni interne. Il catalogo
persistente server-side è disponibile anche quando l'agent è offline.
Un elenco memorizzato non costituisce una conferma del profilo attivo:
le azioni immediate continuano a richiedere un catalogo OBS live e output
fermi. Il futuro scheduler consulterà il catalogo memorizzato e dovrà
verificare nuovamente le scelte dopo l'apertura OBS.

Gli agent 0.2.1 continuano a fornire stato, controllo e telemetria; la
webapp può conservare i cataloghi live che ricevono. Non acquisiscono
miniature. Per rollback ripristina backup coerenti.
