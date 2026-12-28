# StreamControl 0.2.1 Alpha — aggiornamento da 0.2.0

1. Esegui backup del database, dei file Web e di private/config.php. Non
   rigenerare app_key e non riaprire il setup.
2. Carica i nuovi sorgenti completi nella root del repository, compresa la
   cartella nascosta .github. Attendi tutte le Actions verdi. Gli artifact
   e l'installer sono identificati da 0.2.1.
3. Carica webapp/public e webapp/private sulle rispettive cartelle Aruba,
   sovrascrivendo soltanto i file distribuiti. Conserva config.php e i file
   .htaccess. Apri la dashboard; il footer deve indicare 0.2.1.
4. La migrazione crea due tabelle aggiuntive, sc_obs_details e
   sc_obs_command_targets, con CREATE TABLE IF NOT EXISTS. Non altera
   utenti, agent, associazioni, impostazioni, stato e storico comandi OBS.
   Da una versione precedente a 0.2.0 si applicano anche le migrazioni
   precedenti (vedi AGGIORNAMENTO_0.2.0.md).
5. Chiudi realmente il vecchio agent dalla tray; installa 0.2.1 come stesso
   utente Windows oppure sostituisci l'intera cartella portabile.
   Non cancellare %LOCALAPPDATA%\StreamControl: agent.dat e obs.dat mantengono
   associazione e password/porta OBS. Il nuovo consenso remoto per la scelta
   di profilo e raccolta scene è disattivato per impostazione predefinita.
6. Apri OBS e verifica il catalogo locale. Se desideri cambiarlo dalla
   dashboard, abilita «Consenti anche il cambio remoto di profilo e
   raccolta scene» e salva. Se hai più NIC/gateway, scegli la scheda di
   rete da monitorare e salva.
7. Collauda su una regia di prova, con destinazione streaming privata/non in
   elenco. Verifica prima OBS locale, poi i comandi e la telemetria remota.

Gli agent 0.2.0 restano operativi per apertura/chiusura e start/stop;
non forniscono profili né telemetria estesa, per cui la dashboard mostra
valori non disponibili. L'agent 0.2.1 può operare localmente con una
webapp precedente; la telemetria estesa viene inviata solo dopo la
negoziazione del supporto. Per un rollback ripristina backup coerenti.
