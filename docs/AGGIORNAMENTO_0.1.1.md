# StreamControl 0.1.1 — aggiornamento da 0.1.0

## Installazione esistente (Aruba)
1. Fai una copia di sicurezza del database e di `private/config.php`.
   **Non rigenerare app_key**, non reinstallare il database e non eseguire setup.
2. Carica i file di webapp/public e di webapp/private sulle rispettive cartelle,
   sovrascrivendo soltanto i file distribuiti. Il pacchetto non contiene config.php.
   Non usare funzioni FTP che cancellano i file remoti non presenti localmente.
   Mantieni i file nascosti .htaccess e controlla che private non sia accessibile.
3. Ricarica index.php e accedi con la stessa password e lo stesso TOTP.
   Setup e installazione guidata rispondono 404 per un'installazione completata.
4. Nessuna migrazione SQL è necessaria in questa release, e non cambia l'API
   di pairing/heartbeat. Agent 0.1.0 e 0.1.1 possono coesistere.

## Agent Windows
1. Chiudi realmente il vecchio agent (dalla tray, se disponibile, seleziona Esci).
2. Installa la nuova build 0.1.1 con la stessa identità utente Windows; in alternativa
   sostituisci l'intera cartella portabile, non solo il file exe.
3. Le credenziali rimangono in %LOCALAPPDATA%\StreamControl\agent.dat;
   non cancellarle. Al successivo avvio la postazione resta associata.
4. Nel pannello Impostazioni applicazione scegli le opzioni e premi Salva.
   L'avvio automatico scrive solo il valore StreamControlAgent nella chiave
   HKCU\Software\Microsoft\Windows\CurrentVersion\Run; non servono privilegi
   amministrativi. Si attiva al login dell'utente, non al boot senza login.
   Impostazioni non sensibili: preferences.json nella stessa cartella locale.
5. Con «Minimizza o chiudi...» abilitato la X e il pulsante minimizza nascondono
   la finestra nella tray. Doppio clic o Apri StreamControl la riportano in primo
   piano. Per terminare davvero, Esci dall'agent e conferma.
6. Verifica gli heartbeat dal browser anche a finestra nascosta. Disabilita e
   riabilita la partenza automatica, poi verifica dopo un logout/login di prova.

## Nuova installazione
Vedi INSTALLAZIONE_ARUBA.md. Non è obbligatorio modificare config.php a mano.
Il wizard non compare se il config esiste: non cancellare quest'ultimo per
provare la nuova UI su un'installazione attiva. Usa una cartella separata e un
database di test nuovo e vuoto per verificare il flusso.

## Verifiche
Il nuovo sorgente richiede il collaudo GitHub Actions e il test Windows reale.
Build e test PHP/MySQL non sono eseguibili nell'ambiente locale di preparazione.
Il QR è stato generato e decodificato con un decoder indipendente su un segreto
fittizio. Non sono stati verificati personalmente accesso e aggiornamento Aruba.
