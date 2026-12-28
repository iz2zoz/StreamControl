# Aggiornamento StreamControl 0.2.0 Alpha

1. Prima di tutto fai un backup coerente del database e di private/config.php.
   Non rigenerare app_key e non riaprire il setup.
2. Carica i nuovi sorgenti nella root del repository, compresa .github.
   Verifica tutte le Actions (wizard, legacy, migration, test WebSocket, Windows).
   Gli artifact sono identificati da 0.2.0; non scaricare una vecchia build.
3. Carica webapp/public e webapp/private sulle rispettive cartelle Aruba,
   sovrascrivendo soltanto i file distribuiti. Conserva config.php e .htaccess
   (file nascosto); non cancellare altri file remoti.
4. Apri la dashboard (footer 0.2.0). La migrazione crea due nuove tabelle
   sc_obs_status e sc_obs_commands, senza cancellare dati. Richiede CREATE TABLE;
   da 0.1.0/0.1.1 applica anche la migrazione account 0.1.2 (ALTER TABLE).
   Password, MFA, agent e relative credenziali rimangono validi.
5. Chiudi davvero l'agent Windows dalla tray, quindi installa 0.2.0 con lo
   stesso utente Windows. Oppure sostituisci l'intera cartella portabile.
   Non cancellare %LOCALAPPDATA%\StreamControl o agent.dat. Non serve riassociare.
6. Configura OBS come descritto in GESTIONE_OBS.md. Prima verifica il controllo
   locale, poi abilita il controllo remoto su un solo PC di prova.
7. Collauda tutto su un profilo OBS con destinazione di streaming privata/non
   in elenco e nessuna diretta reale in corso. Non usare il rilascio alpha
   su una postazione di produzione prima del collaudo.

Gli agent precedenti possono rimanere associati durante l'aggiornamento: non
trasmetteranno telemetria OBS e non riceveranno comandi. L'agent 0.2.0 può
gestire OBS localmente anche senza server; con una vecchia webapp non avrà
controllo remoto. Non usare una vecchia webapp su un database con account
multipli di versioni successive; per un rollback ripristina backup coerenti.
