# StreamControl 0.10.1 alpha — installazioni personalizzate

Questa release rimuove il vincolo introdotto nella 0.10.0: non era possibile
abilitare gli aggiornamenti remoti se l'agent era stato installato con Inno Setup
in una cartella diversa da quella predefinita.

## Aggiornare

1. Caricare i sorgenti completi, inclusa .github, nel repository e attendere
   il CI verde.
2. Aggiornare l'agent personalizzato **una volta manualmente** tramite il nuovo
   installer, scegliendo la stessa cartella già in uso (per esempio
   `C:\StreamControlAgent`). Chiudere prima l'agent dall'area di notifica e OBS,
   lontano dalle dirette. Non disinstallare né rimuovere i dati utente.
3. Il contenuto della webapp, eccetto i riferimenti di versione/cache CSS,
   non cambia rispetto a 0.10.0. Si può mantenere la webapp 0.10.0 in uso oppure
   aggiornare i file (preservando config.php, miniature e temi).
4. Nell'agent, Setup → Aggiornamenti agent: comparirà il percorso riconosciuto
   da Inno Setup. Scegliere Su comando amministratore e salvare. La chiave già
   configurata in Solo notifica resta valida; non occorre rigenerarla.
5. Se la release 0.10.0 è già stata pubblicata, non modificarla. Pubblicare
   0.10.1 tramite il workflow Publish signed Windows release, dopo CI verde.
   L'agent 0.10.1 rileverà la stessa versione, senza installarla. Per collaudare un
   aggiornamento remoto reale, pubblicare in seguito 0.10.2. Una 0.10.0 già
   installata nel percorso standard e autorizzata localmente può aggiornarsi
   alla 0.10.1 direttamente; il nuovo probe riconosce i job precedenti solo nel
   percorso standard.

## Verifiche e protezioni

- Viene usata la registrazione di disinstallazione Inno Setup relativa
  all'AppId di StreamControl in HKCU (viste 32 e 64 bit). Il percorso registrato,
  l'eseguibile realmente in esecuzione e il disinstallatore devono coincidere.
  È richiesto StreamControl.Updater.exe. Non sono ammessi percorsi di rete,
  radici dei dischi, directory di sistema, directory dei dati, copie portabili
  o junction/symlink nel percorso. Una cartella dedicata su un disco locale fisso,
  scrivibile dall'utente, è supportata.
- Durante il salvataggio e prima della consegna al helper si effettua una
  prova reale di scrittura temporanea. La modalità Solo notifica continua a
  funzionare anche senza un'installazione compatibile.
- Il helper ricava e verifica indipendentemente il percorso del processo
  genitore e la registrazione locale. Il job è vincolato a tale percorso; il
  server non riceve né può imporre il percorso. Il setup usa /DIR con il percorso
  verificato; il probe e il riavvio usano la medesima installazione.
- Backup e firma rimangono obbligatori. Per funzionare anche su volumi diversi,
  il ripristino copia prima lo stato fallito nella cartella del job, poi
  ricostruisce i file precedenti nella directory originale. Non sposta
  l'intera directory dell'agent. Le prove del filesystem verificano che i
  file precedenti siano ripristinati e quelli nuovi rimangano consultabili
  nella copia dello stato fallito. Se la copia o il ripristino non riescono,
  l'agent non viene avviato automaticamente e serve recupero manuale.
  Il ripristino dei file non è atomico e non ripristina le voci di registro
  Inno o eventuali migrazioni dati non retrocompatibili.
- Restano le protezioni OBS/palinsesto/firma 0.10.0, documentate in
  RELEASE_0.10.0.md. Non è stato eseguito un aggiornamento di produzione
  in questo ambiente.

Il CI include una prova sui percorsi e registrazioni simulati e il backup/
ripristino; inoltre installa il nuovo setup in una cartella personalizzata
del runner Windows e controlla la vera registrazione Inno prima di
rendere disponibile l'artifact. La stessa prova è nel workflow firmato.
