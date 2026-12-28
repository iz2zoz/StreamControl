# StreamControl 0.4.2 Alpha — aggiornamento webapp

## Novità

- Menu **Setup sistema**, con quattro schede: Associa regia, Associa YouTube,
  Cron e Guida Google Cloud.
- Configurazione OAuth separata dalla gestione operativa YouTube. Credenziali e
  autorizzazione canali riservate agli amministratori; gli operatori possono
  associare le regie e sincronizzare gli inventari. Gli utenti in consultazione
  non accedono alla configurazione.
- Più spazio tra le azioni, tra le schede canale e tra il selettore della regia
  e l'avviso/primo campo del modello; layout responsive.
- Guida integrata per abilitare YouTube Data API v3, impostare consenso OAuth,
  creare il client web, copiare il redirect URI, autorizzare i canali e
  verificare le autorizzazioni per l'uso continuativo.
- L'indirizzo OAuth rimane invariato. Il vecchio indirizzo pairings.php
  reindirizza alla scheda Associa regia.

## Aggiornamento dalla 0.4.1

1. Crea un backup dei file dell'installazione e del database.
2. Estrai il pacchetto webapp. Sovrascrivi i file distribuiti dentro
   webapp/public e webapp/private con quelli nuovi, preservando
   private/config.php e qualsiasi dato/configurazione locale.
3. Accedi alla webapp e verifica il numero di versione 0.4.2 nel footer.
   Se il browser mostra ancora il vecchio CSS, premi Ctrl+F5.
4. Verifica Setup sistema → Associa regia e Associa YouTube: le postazioni e
   i canali preesistenti devono essere presenti. Verifica la guida e il cron,
   poi ritorna a YouTube per i modelli e il palinsesto.

Non serve ripetere il setup iniziale, cambiare l'URI su Google Cloud,
riautorizzare canali con token ancora validi, rigenerare la chiave cron,
modificare il database o reinstallare l'agent. L'agent rimane alla 0.4.0.
Non cambiano le regole del palinsesto, del worker e del controllo OBS.

## Collaudo

I test HTTP di GitHub Actions verificano la nuova navigazione, le
autorizzazioni per ruolo, il salvataggio OAuth e il redirect senza contattare
Google, insieme ai test già presenti. Dopo il deploy verifica la grafica e le
funzioni sulle tue regie e su una diretta privata di prova.
