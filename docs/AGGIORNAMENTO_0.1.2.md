# StreamControl 0.1.2 alpha — aggiornamento da 0.1.0/0.1.1

1. Effettua un backup completo del database, della directory di installazione e
   di private/config.php. Conserva la chiave app_key: non rigenerarla.
2. Carica i file di webapp/public e di webapp/private sulle rispettive cartelle
   Aruba, sovrascrivendo soltanto i file distribuiti. Il pacchetto non contiene
   config.php. Non cancellare i file remoti non presenti localmente. Mantieni i
   file nascosti .htaccess. Verifica che private non sia accessibile via HTTP.
3. Apri index.php. La migrazione additiva crea le nuove tabelle e aggiunge tre
   colonne a sc_users. L'account originale attivo viene mantenuto come
   amministratore. Il database deve permettere CREATE TABLE e ALTER TABLE;
   verifica i privilegi prima dell'aggiornamento. Non eseguire il setup e
   non ricreare il database.
4. Accedi di nuovo con email/password/MFA esistenti: le sessioni precedenti
   senza versione di autenticazione vengono invalidate. Controlla il footer
   0.1.2 e il menu Utenti / Il mio account.
5. Crea un utente di prova (consultazione), verifica le autorizzazioni e il
   reset prima di invitare utenti reali. Vedi GESTIONE_UTENTI.md.
6. Gli agent 0.1.0 e 0.1.1 restano compatibili. Non è indispensabile aggiornare
   Windows per usare la gestione account. La build 0.1.2 conserva i dati locali.

Se la migrazione fallisce, verifica il log PHP e i privilegi database.
Non cancellare tabelle e non riaprire il setup. Prima di fare un rollback
ripristina anche il backup DB coerente con la vecchia versione: non usare
la versione precedente su database con nuovi utenti e ruoli.

## GitHub Actions
Carica il contenuto completo della cartella StreamControl nella root del
repository StreamControl (compresa .github/workflows/ci.yml, sostituendo il
vecchio workflow). Esegui il workflow sul nuovo commit e verifica gli esiti
wizard, legacy, migration e Windows. Usa soltanto gli artifact con versione
0.1.2 nel nome. Il pacchetto webapp può essere caricato direttamente dopo il
collaudo. Nessun aggiornamento automatico delle installazioni è fornito.
