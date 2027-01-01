# StreamControl 0.12.3 alpha — Recupero esplicito dell'avvio

Aggiornare prima la webapp e poi l'agent Windows. La migrazione aggiunge una
tabella senza modificare le ricevute esistenti. Non cancellare configurazione,
cache SQLite o chiavi di firma. Il backup 0.12.3 è compatibile in lettura con
gli archivi 0.12.0 e 0.12.1; non importarlo in una webapp precedente.

## Dopo un avvio non riuscito

1. Correggere OBS (per esempio dopo averlo chiuso e riaperto manualmente).
2. Lasciare OBS chiuso o inattivo: niente streaming, registrazione o altre uscite.
3. In modalità AUTO, con cache valida e sincronizzazione al server, selezionare
   l'evento nell'agent e premere **Recupera e avvia**. In alternativa usare lo
   stesso comando nella pagina Override via web (con consenso remoto attivo).
4. Verificare che preparazione, nuovo avvio e streaming risultino riusciti.

Il recupero autorizza una nuova revisione dello stesso evento: titolo, orari,
profilo, raccolta scene, associazione YouTube e link rimangono invariati. Il
precedente errore è visibile nello storico nella pagina Override. L'agent
ripete la preparazione e verifica l'identità della nuova istanza prima di
avviare. Lo stop mantiene l'orario pianificato; un'istanza aperta manualmente
rimane aperta dopo lo stop, come già previsto dalle protezioni di proprietà.

È consentito durante la finestra dell'evento, almeno tre minuti prima dello
stop, con esito precedente certamente fallito/saltato o preparazione fallita.
Non adotta uno stream attivo, non ripete avvii già riusciti o incerti, non
annulla uno skip manuale né rianima un broadcast già concluso. In questi
casi verificare YouTube Studio e gestire manualmente o riprogrammare.
La nuova revisione non può partire senza un'autorizzazione esplicita salvata
in SQLite; se la risposta si perde, sincronizzare e ripetere il comando.
Non si tenta il recupero offline.

Per la pubblicazione, il workflow firmato usa la nuova versione **0.12.3**.
Un tag già esistente non può essere sovrascritto: l'errore del workflow ora
esplicita questo e altri controlli preliminari.

## Test consigliato (regia di prova)

- Programmare una live privata, lasciare che lo scheduler apra OBS, chiuderlo
  manualmente e riaprirlo prima dello start pianificato.
- Attendere il fallimento dello start, eseguire il recupero dall'agent.
- Controllare nuova preparazione, start, stesso link, stop all'orario previsto.
- Ripetere il test con un altro evento e il comando web.
- Provare il recupero mentre OBS registra o trasmette: deve essere rifiutato.
- Provare a ripetere un avvio riuscito o incerto: deve essere rifiutato.
