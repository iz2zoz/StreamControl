# Aggiornamento StreamControl 0.3.0 → 0.4.0 alpha

**Prima prova con un canale/regia di test e visibilità privata.** La release
introduce chiamate reali a YouTube. Non abilitare l'automazione direttamente su
una regia in produzione.

1. Sospendi gli avvii automatici sugli agent e termina eventuali dirette prima
   dell'aggiornamento. Fai backup del database, della directory webapp e di
   `private/config.php` (contiene l'app key, indispensabile per decifrare MFA e OAuth).
2. Carica i file della nuova webapp sovrascrivendo quelli distribuiti. **Non
   sostituire né rigenerare il config, non riavviare il wizard di installazione.**
   Conserva le protezioni della cartella private e verifica che sia irraggiungibile
   via HTTPS.
3. Accedi con l'account esistente; apri YouTube e Palinsesto. Le nuove tabelle
   `sc_yt_settings`, `sc_yt_channels`, `sc_yt_templates`, `sc_yt_jobs` vengono create
   in modo additivo. Non si eliminano utenti, regie, eventi o risultati.
4. Abilita PHP cURL nell'hosting se necessario, oltre ai requisiti già esistenti.
5. Compila tramite GitHub Actions e aggiorna gli agent con l'installer 0.4.0
   (chiudili correttamente prima dell'installazione). Le associazioni e la cache
   locale restano nella directory dati dell'utente Windows. Non disinstallare
   cancellando i dati. Il nuovo agent mostra anche gli eventi YouTube in attesa;
   l'agent 0.3.0 ignora il nuovo campo e riceve solo eventi autorizzati.
6. Configura Google e il worker seguendo [YouTube](YOUTUBE.md). Esegui il collaudo
   privato completo prima di riattivare AUTO.

Per tornare alla 0.3.0: sospendi prima AUTO e il cron, risolvi le dirette
YouTube create (in Studio), ripristina applicazione e database dal backup
coerente. **Non effettuare un downgrade lasciando attive le nuove righe di
palinsesto YouTube:** il vecchio server non conosce il gate di autorizzazione.
Il backup DB/chiave deve essere conservato cifrato.
