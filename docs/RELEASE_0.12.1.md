# StreamControl 0.12.1 alpha — Correzioni operative

Aggiornare prima la webapp, conservando configurazione e personalizzazioni;
poi caricare i sorgenti su GitHub e, con CI verde, creare la release firmata
dell'agent. La migrazione aggiunge tre tabelle senza sovrascrivere i dati.
I backup della 0.12.0 restano leggibili. La chiave di firma e il cron esistente
non cambiano.

## Registro attività

Menu Registro (amministratori): conservazione automatica 30, 90, 180 o
365 giorni, oppure senza limite. Default 180 giorni, anche per dati già
presenti. Il cron già configurato cancella al massimo 1000 righe per passaggio.
La pulizia manuale permette lo stesso taglio o anche tutto il registro; richiede
password e nuovo MFA, elimina fino a 1000 righe per richiesta e registra
l'operazione. Ripetere se necessario. I log cancellati non sono recuperabili
senza backup. Restano eventi, esiti, storico telemetria, comandi e prove
operative; eventuali cambi override documentati solo nel registro
non saranno più visibili nello storico. Conservazione aggregati di telemetria
resta separata nella pagina Storico.

## Centro allarmi

- Controlla ora per aggiornare la situazione.
- Pulisci allarmi chiusi elimina fino a 1000 incidenti realmente chiusi
  (nessuna notifica in attesa). Non tocca le anomalie attive.
- Risolto manualmente appare per anomalie di preparazione, avvio o YouTube
  di eventi oltre l'orario di chiusura, senza override attivo. Confermare solo
  dopo avere verificato che il problema sia risolto. Si conservano segnalazione
  e chiave di deduplicazione fino a chiusura effettiva del monitoraggio: una
  stessa anomalia storica non si riapre a ogni controllo; compare tra i chiusi
  con etichetta "Risolto manualmente". Eventuali notifiche in coda di quella
  segnalazione sono annullate. Nuovi incidenti e guasti regia/cron/streaming
  restano monitorati e non sono silenziabili da questo comando.
- Una regia offline, una live interrotta o un cron in ritardo non possono
  essere dichiarati risolti senza nuovo riscontro.

## Palinsesto

Per gli eventi passati (orario nominale di chiusura raggiunto):

- Riprogramma apre il modulo con titolo, durata, profilo, raccolta, anticipi e
  ritardi originali, e se disponibile modello YouTube. Scegli la nuova data
  e salva. La nuova occorrenza ha un ID indipendente, un nuovo link se è
  associato un modello YouTube, e non eredita gli esiti del tentativo passato.
  Verifica sempre modello e destinazione; il vecchio video non cambia.
- Rimuovi nasconde l'evento dalla vista centrale e dalla lista dell'agent
  0.12.1 al sync: preserva record, esiti, storico, link e journal operativo.
  Le riserve locali ancora in corso non sono nascoste. Includi rimossi e
  Mostra di nuovo rendono l'operazione reversibile. Non è un DELETE fisico.
  Gli eventi futuri non possono essere rimossi con questa azione.
- La visualizzazione delle fasi in attesa usa un indicatore neutro, non rosso.

## Override e test su una regia

La 0.12.0 limitava gli interventi di avvio a due ore dalla preparazione.
Ora l'avvio è disponibile anche per un evento futuro nel palinsesto eseguibile
dell'agent (fino a 30 giorni), con 0.12.1 sia webapp che agent.

1. Usa una regia di test, con OBS configurato e profilo conosciuto. Prima
   prova un evento solo OBS con destinazione privata/sicura, anche due giorni
   più avanti. Controlla che l'AUTO sia abilitato e palinsesto confermato.
2. Nella webapp apri Override / controllo evento oppure selezionalo
   nell'agent. Per la webapp abilita anche il consenso override remoto.
   Se un comando non è disponibile è indicato il motivo (es. cache,
   sincronizzazione, consenso, evento esaurito, profilo/configurazione).
3. Conferma Avvia ora. Se l'anticipo supera due ore dalla preparazione,
   l'encoder conserva la durata prevista misurata dall'effettivo avvio,
   non resta attivo fino alla data originale. Nelle due ore precedenti si
   mantiene il normale comportamento di anticipo; ritardi spostano lo stop.
   Verifica l'avvenuto avvio con telemetria OBS e stato YouTube, non solo
   con la ricevuta della richiesta.
4. Su uno stream posseduto dallo scheduler prova Prolunga, Ripristina auto
   e Termina ora. Lo stop anticipato rispetta la prova dell'istanza e dello
   stream. Non può essere usato per arrestare uno stream manuale non
   riconosciuto. La chiusura OBS mantiene il ritardo previsto e il vincolo
   che OBS sia stato aperto dallo scheduler.
5. La stessa occorrenza avviata anticipatamente non può essere rilanciata
   al vecchio orario: il server trasmette un indicatore di consumo nel
   palinsesto, la macchina conserva il proprio stop se ha già la prova
   locale. Per un altro tentativo crea una nuova occorrenza.
6. Sospendi avvio resta limitato alle due ore prima della preparazione
   per evitare di riservare una regia per giorni. Blocchi AUTO/cache,
   conflitto con altra regia/chiave, orologio, proprietà e stato YouTube
   restano in vigore. Un broadcast YouTube soltanto creato (staged) ma
   non ancora associato alla chiave non è eseguibile: questa release non
   anticipa automaticamente il binding. Se serve, riprogramma il broadcast
   e verifica il link prima di avviare.

Test aggiunti in CI: override futuro e ricevuta su HTTP, blocco delle
occorrenze già eseguite su nuova cache, tempi e proprietà locali,
compatibilità backup, archiviazione e manutenzione MySQL/MariaDB,
autorizzazioni e MFA.
