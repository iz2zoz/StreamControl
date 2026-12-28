# StreamControl 0.7.0 Alpha — Override del palinsesto

Aggiornare webapp e agent dalla 0.6.0. Fare prima backup di file, database
e cache/credenziali locali, a dirette ferme e senza override attivi.
Sovrascrivere i file distribuiti webapp/public e webapp/private, preservando
private/config.php, assets/custom.css e immagini personali. Caricare il sorgente
completo su GitHub, inclusa .github, attendere i job CI e aggiornare l'agent
chiudendo prima quello precedente anche dall'area di notifica. Verificare 0.7.0
in entrambi. Non serve riassociare regie o autorizzare nuovamente YouTube.

Il database riceve automaticamente due tabelle additive (sc_override_state e
sc_override_commands) tramite ensureScheduleSchema, con CREATE TABLE IF NOT
EXISTS. Occorrono i normali permessi CREATE TABLE già usati nelle versioni
precedenti. La cache SQLite mantiene lo stesso formato di documento con nuovi
campi opzionali. Non retrocedere alla 0.6.x mentre un override è attivo.

## Utilizzo

Nell'agent: scheda Palinsesto, selezionare un evento pronto ed usare il pannello
Override. Per abilitarlo dalla webapp, in configurazione OBS attivare
"Consenti override remoto del palinsesto" oltre al consenso generale remoto,
salvare prima di impegnare la regia. Il nuovo consenso è inizialmente disattivato.

Nella webapp: Palinsesto → Override / controllo evento, oppure Regia live →
Override evento. La dashboard indica l'override segnalato dalla regia.
Lo stato è quello dell'ultimo sync, non una conferma immediata.

| Comando | Comportamento |
|---|---|
| Sospendi avvio | Prima dello start, riserva la regia e blocca preparazione/start fino a un intervento. |
| Avvia ora | Prepara se necessario, seleziona profilo/raccolta e avvia lo stream dell'evento. Se anticipato, mantiene lo stop originale; se posticipato, mantiene la durata encoder prevista spostando lo stop secondo il ritardo effettivo. |
| Termina ora | Stop anticipato solo di uno stream con prova di proprietà verificata. Eventuale chiusura OBS dopo il ritardo originario misurato dallo stop effettivo. |
| Prolunga | Aggiunge 15/30/60/120 minuti allo stop effettivo (o all'istante corrente, se successivo), oppure lo sospende a tempo indeterminato. |
| Ripristina auto | Prima dell'inizio ripristina le fasi normali o recupera la preparazione; se lo start previsto è già passato, avvia se autorizzato. Dopo lo start torna allo stop originale; se già passato, termina subito. |

La sospensione deve essere richiesta prima che lo scheduler abbia già saltato
o eseguito lo start. Un evento concluso, saltato o incerto non viene riavviato
automaticamente. L'avvio anticipato di un evento non ancora riservato è
limitato alle due ore precedenti la preparazione. Anche gli avvii tramite
override richiedono consenso AUTO, orologio verificato, cache valida e
broadcast YouTube già pronto se associato. Non è un bypass di OBS: la prova
di processo/stream rimane indispensabile per stop e close.

Un solo override attivo per regia. In caso di sovrapposizione l'evento
successivo non può prendere possesso dell'encoder: può essere saltato con
esito conflitto e non viene automaticamente spostato. La pagina web mostra
gli eventi successivi e controlla i conflitti conosciuti con la stessa chiave
YouTube su altre regie; non può garantire un blocco distribuito in caso di
interventi locali offline, OBS esterni o modifiche direttamente su YouTube.
Verificare sempre la destinazione del profilo OBS.

## Sicurezza e persistenza

I comandi web richiedono amministratore/operatore, CSRF, consenso della macchina
e stato sincronizzato negli ultimi 20 secondi. Validità di consegna 60 secondi,
ID univoco, revisione evento e token di stato. La macchina salva atomicamente
override e ricevuta: una consegna duplicata non esegue nuovamente l'azione.
Il sync avviene ogni circa 5 secondi con consenso remoto attivo.
"Acquisita" significa che la macchina ha registrato la richiesta; verificare
gli esiti delle fasi nel palinsesto. Nessun reinvio automatico dopo esito
incerto. Le richieste degli operatori e i cambi di stato dell'agent vengono
registrati nel registro. Un override già acquisito continua anche offline e
dopo riavvio. La revoca del controllo remoto non annulla un override acquisito.
Un salto d'orologio o un'interruzione durante comando richiedono verifica.

Quando uno stop/start/prepare non è verificabile, l'override passa a
"Verifica necessaria", mantiene la riserva e non riprova. Controllare OBS
localmente. Il pulsante preesistente "Prendi controllo manuale" sull'agent
permette di annullare le fasi residue e disabilita i nuovi avvii; non ferma
uno stream già attivo. Riabilitare l'automazione dopo aver verificato OBS.

L'override non modifica gli orari pubblicati in YouTube Studio e non crea
nuovi broadcast. Il link rimane quello dell'evento, e l'avvio/arresto della
diretta su YouTube dipende dalla configurazione auto-start/auto-stop e dallo
stato effettivo del broadcast. La sequenza scene resta ad Advanced Scene
Switcher: verificare eventuali macro basate sull'orario originale.

## Collaudo prima dell'uso su una regia reale

- CI verde, in particolare Scheduler.Tests, PHP unitari, integrazione
  HTTP/MySQL nei setup wizard/legacy e migrazione.
- Con evento di prova non in elenco: sospendere prima dell'avvio, superare
  l'orario, avviare e verificare lo spostamento della fine.
- Avviare in anticipo e controllare che lo stop originario venga mantenuto;
  fare stop anticipato e verificare ritardo chiusura effettivo.
- Prolungare 15 minuti e a tempo indeterminato; verificare stop/close rinviati.
- Ripristinare prima e dopo lo stop nominale.
- Interrompere il collegamento web dopo acquisizione; riavviare l'agent a
  stream attivo senza riavviare OBS e verificare persistenza/proprietà.
- Provare utenza viewer, consenso disabilitato, richiesta scaduta, cambio
  revisione e un evento successivo sovrapposto. Non usare una live pubblica.
- Verificare da mobile e tablet. I test fixture non sostituiscono il collaudo
  reale di OBS/YouTube e della compilazione Windows.
