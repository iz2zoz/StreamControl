# Profili, raccolte scene e telemetria — 0.2.1 Alpha

## Profili e raccolte scene

OBS deve essere aperto, autenticato su WebSocket 5.x e con tutti gli output
fermi. L'agent carica i profili e le raccolte scene realmente disponibili
tramite GetProfileList / GetSceneCollectionList. Vengono mostrati fino a 32
nomi per categoria, ciascuno fino a 128 byte UTF-8 (incluso il nome attivo
se presente nel catalogo). Non utilizzare credenziali come nomi.

Nel pannello Controllo OBS seleziona un elemento e premi Applica profilo
oppure Applica raccolta. Il comando usa SetCurrentProfile o
SetCurrentSceneCollection. Verifica il nome attivo riportato da OBS
prima di segnalare successo; se la connessione si interrompe durante il
cambio, tenta soltanto di leggere lo stato, senza rinviare il comando.

Il controllo remoto di queste selezioni richiede un consenso ulteriore
nell'agent. L'operatore sceglie dalla stessa lista e la richiesta è
verificata nuovamente sia nel server sia nell'agent. Streaming,
riconnessione, registrazione, output attivi/non verificabili o cataloghi
non aggiornati impediscono il cambio remoto. Non si può creare, cancellare,
rinominare o modificare le impostazioni interne dei profili dalla webapp.
Non vengono letti/trasmessi stream key, URL di ingest, credenziali o contenuti
delle scene. Nessun avvio automatico dopo un cambio. Le macro Advanced Scene
Switcher rimangono gestite da OBS; verificare i loro effetti durante il
cambio di raccolta, perché non esiste ancora un coordinamento atomico tra
plugin, operazioni manuali di OBS e comandi di StreamControl.

## Telemetria locale e remota

Il dettaglio regia mostra:
- Stato dell'encoder/registrazione e profilo/raccolta attivi.
- Bitrate streaming calcolato dalla differenza di outputBytes di OBS divisa
  per il tempo monotono fra due campioni. Mb/s decimali (1 Mb/s = 1000 kb/s).
- Durata e congestione dello stream (0–100%), frame saltati e totali del
  flusso, frame saltati nell'intervallo appena campionato.
- FPS effettivi, tempo medio render, CPU riportata da OBS, memoria del
  processo OBS, contatori di frame saltati del thread render e output.
  I contatori sono quelli di OBS e non sono necessariamente reset a ogni
  evento YouTube; non sono classificazione end-to-end delle perdite.
- Upload/download complessivi della scheda di rete scelta (contatori
  Windows GetIPStatistics, differenza tra due campioni), inclusi gli altri
  programmi e il traffico LAN. Non misurano la capacità Internet.
- Nell'elenco regie: stato streaming, profilo, bitrate e sintetico indicatore
  di flusso, upload/download della rete per confronto tra regie.

Selezione scheda: nella configurazione dell'agent, Automatica sceglie
soltanto se c'è una singola interfaccia attiva con gateway; se ce ne sono
diverse selezionare esplicitamente quella corretta. Non sommare VLAN, VPN
e schede fisiche per evitare doppi conteggi. La telemetria non genera
traffico di test e non misura la saturazione della linea Internet.
Solo il nome visibile della scheda (non IP, MAC o identificatore) è inviato.

Campionamento locale circa 5 secondi, heartbeat dettagliato ogni 10 s
nominali, refresh dashboard ogni 15 s e dettaglio ogni 10 s quando
l'utente non sta interagendo. Il database conserva solo l'ultimo campione
per regia; nessuna serie storica di telemetria. Se manca un campione
recente, la regia è revocata, una scheda cambia o i contatori si azzerano,
si mostra — invece di riutilizzare dati precedenti. Il primo campione
dopo avvio/reset non fornisce un bitrate. Telemetria server non aggiornata
dopo 35 s.

Indicatore flusso: congestione >=50%, frame saltati nel campione o bitrate
zero richiedono attenzione; «Flusso regolare» richiede streaming attivo,
bitrate positivo, congestione sotto la soglia e nessun nuovo frame
saltato. Se mancano misure, «Campionamento». È una valutazione locale
indicativa, non conferma che l'evento YouTube sia pubblico o ricevuto.

## Collaudo
1. Avvia OBS; scegli profilo/raccolta in locale e verifica il nome effettivo.
2. Abilita il consenso remoto supplementare; prova lo stesso dalla webapp,
   poi disabilitalo e verifica il rifiuto.
3. Prova cambio profilo durante registrazione, streaming, replay buffer o
   altro output attivo: deve essere rifiutato.
4. Rinomina un profilo manualmente prima che un comando venga consegnato:
   il vecchio nome non deve essere accettato.
5. Con destinazione streaming privata/non in elenco, confronta bitrate e
   contatori con Statistiche di OBS. Verifica che il traffico misurato
   della NIC segua le statistiche Windows; non avviare speed test in live.
6. Ferma e riavvia OBS/streaming, scollega e ricollega la rete, cambia
   adattatore e verifica che primo campione, reset e stale non generino
   valori inventati. Testa almeno due agent, uno 0.2.0 e uno 0.2.1.

## Dopo il collaudo
Scheduler/palinsesto locale (0.3.0): per ciascuna diretta, regia, profilo,
raccolta scene, istanti apertura/preparazione/start/stop/chiusura. La sequenza
deve verificare profilo e raccolta prima di iniziare lo streaming e non
proseguire se la configurazione richiesta manca. Integrazione YouTube a
seguire. Nessun automatismo temporale in 0.2.1.
