# StreamControl 0.7.1 Alpha — chat YouTube e CI

## Aggiornamento

A dirette ferme e senza override attivi, eseguire un backup del database,
della configurazione web e della cache/credenziali dell'agent. Sovrascrivere
i file distribuiti di webapp/public e webapp/private preservando
private/config.php, assets/custom.css e le proprie immagini. Caricare il
sorgente completo su GitHub (inclusa .github), attendere CI e installare
l'agent 0.7.1 dopo aver chiuso il precedente anche dalla tray. Non occorre
riassociare le regie o riautorizzare Google. Se si proviene dalla 0.6.x leggere
anche [le istruzioni 0.7.0](RELEASE_0.7.0.md).

La migrazione YouTube aggiunge tre colonne nullable tramite ALTER TABLE:
`sc_yt_templates.chat_enabled`, `sc_yt_jobs.chat_enabled` e
`sc_yt_jobs.chat_confirmed_at`. Occorrono i permessi ALTER; la migrazione
parte automaticamente quando si accede alle funzioni YouTube/palinsesto o
il worker esegue. Le righe esistenti, i link e gli stati di armamento sono
preservati. Non reinstallare da zero e non cancellare tabelle.

## Chat

- Nel modello YouTube scegliere Chat in diretta: No (predefinito) o Sì.
  Si può cambiare la preferenza dei modelli salvati per i soli eventi futuri.
- Ogni nuova occorrenza copia la scelta dal modello al momento della
  programmazione; i modelli precedenti senza scelta usano No per nuovi eventi.
  Gli eventi già programmati prima della migrazione restano non specificati.
- Sui singoli eventi (YouTube o Palinsesto) si può modificare la preferenza
  senza modificare lo scheduler. Con No compare un avviso non bloccante.
  Quando esiste il video, seguire il link a YouTube Studio, aprire Modifica /
  Personalizzazione, disabilitare la chat dal vivo e salvare. La conferma
  facoltativa registra la verifica manuale e può essere annullata.
- La preferenza non modifica realmente la chat, nemmeno con Sì: le API
  pubbliche non espongono questo comando. Nessuna conferma è obbligatoria
  per la creazione, l'armamento o lo streaming. Non cambiare la classificazione
  del pubblico per disattivare la chat. Sì non è ammesso per i video per bambini.

Riferimenti: https://developers.google.com/youtube/v3/live/docs/liveBroadcasts/insert
e https://support.google.com/youtube/answer/9826490.

## Debug 0.7.0

Nel log Windows il test “held reservation blocks conflicting occurrence”
usava un secondo evento oltre la validità della cache. Il fixture simula ora
un rinnovo del sync per verificare il conflitto separatamente dalla scadenza,
testata anch'essa. Nessun rilassamento delle regole dello scheduler.
Le tre varianti CI web della 0.7.0 erano passate; la build Windows si fermava
prima della pubblicazione WPF. I nuovi test di PHP, migrazione, integrazione
e C# devono passare in GitHub Actions. Non è stato eseguito il collaudo
reale di OBS, YouTube o della build Windows in questa sessione.

Resta da aggiornare e collaudare la dipendenza SQLitePCLRaw.lib.e_sqlite3
2.1.11, segnalata da NU1903 (CVE-2025-6965;
https://github.com/advisories/GHSA-2m69-gcr7-jv3q). Il warning non causava
il fallimento del test; non è stato soppresso.

## Collaudo

- CI verde, sia Web sia Windows (inclusi i test di regressione chat).
- Modello di prova No, creazione evento, link Studio e avviso presente.
- Confermare e riaprire l'avviso, cambiare preferenza e verificare che
  orari, revisione, link e stato del broadcast non cambino.
- Verificare che un evento pronto non confermato sia eseguibile; provare
  anche Sì e la modifica di un modello dopo aver programmato un evento.
- Testare override su un evento privato/non in elenco seguendo il piano
  della 0.7.0, poi verificare da desktop, tablet e mobile.
