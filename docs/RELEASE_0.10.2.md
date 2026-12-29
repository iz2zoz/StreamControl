# StreamControl 0.10.2 alpha — diagnostica e collaudo aggiornamenti

Release a basso impatto operativo, per collaudare un aggiornamento firmato
reale dalla 0.10.1. Resta Windows x64; non viene introdotto il supporto x86.

## Novità

### Webapp

- Nella pagina Aggiornamenti: versione, ora dell'ultimo contatto specifico
  del servizio aggiornamenti, corrispondenza della firma e stato della
  compatibilità. Una regia può essere compatibile anche se temporaneamente
  occupata; la richiesta viene accodata ma non installata subito.
- Separazione tra requisiti **Agent** e **Server**. Il server distingue OBS
  mancante/aperto/non recente, comandi pendenti, eventi entro 30 minuti,
  override, revisione e freschezza del palinsesto.
- La stessa verifica centrale si applica già prima dell'offerta del download,
  e viene ripetuta prima del claim. Evita download inutili quando la
  regia non può essere autorizzata. Nessun indebolimento delle protezioni.
- Storico con orario richiesta, autorizzazione ed esito comprensibile.
  Risultati scaduti/incerti sono visibili anche in assenza di cron, senza
  alterare il DB dalla pagina di consultazione.

### Agent

- Nuova scheda Diagnostica: fotografia locale, aggiornabile e copiabile
  per l'assistenza. Versione, sistema, connessione, OBS, cache/palinsesto,
  override, modalità aggiornamenti, validità installazione, ultimo
  contatto e motivazione del blocco locale/centrale.
- Non vengono inclusi password, token, codici associazione, URL, nomi
  regia, percorsi locali, scene, titoli dirette, PEM o risposte raw.
  La diagnosi non comanda OBS, non modifica il palinsesto e non avvia il
  download. Le condizioni sono istantanee: possono cambiare dopo il controllo.
- La verifica dei prerequisiti locali riutilizza le stesse condizioni
  dello scheduler/update gate, con messaggi più specifici.
- La nuova risposta diagnostica del server è facoltativa: agent e webapp
  0.10.0/0.10.1 rimangono interoperabili. Nessuna modifica alle tabelle.

## Aggiornare e provare il primo update reale

1. Caricare il pacchetto webapp 0.10.2 su Aruba, preservando config.php,
   miniature, sfondi e personalizzazioni CSS. Accedere come amministratore.
   Non occorrono migrazioni DB.
2. Caricare i sorgenti completi nel repository iz2zoz/StreamControl
   (inclusa .github). Attendere StreamControl CI verde, compreso lo smoke
   test di installazione in directory personalizzata.
3. **Non installare ancora manualmente la 0.10.2 sulla regia scelta per il
   test.** Lasciarla sulla 0.10.1, configurata con la chiave pubblica
   già generata e modalità Su comando amministratore.
4. Lanciare manualmente il workflow Publish signed Windows release per
   il commit testato. Il secret SC_UPDATE_SIGNING_KEY deve essere già
   presente nell'environment streamcontrol-release; non rigenerare le
   chiavi, non modificare release pubblicate. La release v0.10.2 deve
   contenere installer win-x64 e streamcontrol-update.json.
5. Nella pagina Aggiornamenti, premere Controlla GitHub ora. La release
   verificata deve risultare 0.10.2.
6. Accodare solo la regia di prova. Per provare le protezioni, lasciare
   OBS aperto inizialmente: l'offerta deve rimanere sospesa. Poi chiudere
   OBS, verificare che la pianificazione sia sincronizzata e senza
   preparazioni imminenti per almeno 30 minuti. Non usare la regia in
   produzione durante il test.
7. Attendere i contatti periodici e il download. La regia dovrà riavviare
   l'agent nella stessa directory. Attendere che la versione appaia
   0.10.2 e lo storico mostri Verificato / Nuova versione verificata.
8. Controllare che credenziale, cache, configurazione OBS, avvio
   automatico e chiave pubblica siano rimasti; aprire la scheda
   Diagnostica e controllare il rapporto.
9. Se un esito è incerto o richiede recupero manuale, non forzare
   ulteriori aggiornamenti. Consultare lo stato locale e i backup in
   %LOCALAPPDATA%\StreamControl\updates. Le procedure di rollback
   non sono atomiche; vedi RELEASE_0.10.1.md e RELEASE_0.10.0.md.

Il CI PHP include un test end-to-end del protocollo con manifest firmato,
server preflight, rifiuto dell'offerta e nuova verifica al claim. Il CI
Windows verifica firma, gestione directory e ripristino di file più la
vera installazione Inno su una directory temporanea. Non sostituisce
il collaudo dell'aggiornamento operativo; disabilitare l'aggiornamento
automatico finché non è stato completato.
