# Gestione utenti e credenziali — 0.1.2 alpha

## Ruoli

- Amministratore: tutte le regie, associazione/revoca, registro, gestione utenti.
- Operatore: tutte le regie, associazione/revoca; nessuna gestione utenti o registro.
- Consultazione: stato di tutte le regie in sola lettura.
- Tutti gli utenti possono gestire il proprio account e hanno MFA obbligatoria.
  Non ci sono ancora organizzazioni separate o permessi per singola regia.

## Nuovo account

1. Accedi come amministratore e apri Utenti.
2. Sblocca la gestione con password e un nuovo codice TOTP (oppure un codice
   di recupero non utilizzato). Lo sblocco dura cinque minuti.
3. Inserisci l'email e scegli il ruolo. Genera invito.
4. Trasmetti il codice monouso in modo privato alla persona interessata
   dopo averne verificato l'identità. Il codice dura 24 ore ed è mostrato
   una volta; non viene spedito automaticamente.
5. L'utente apre enroll.php («Hai un codice di invito o di reset?»), inserisce
   il codice, sceglie una password, associa il QR TOTP alla propria app e
   conferma un codice a 6 cifre. Salva i 10 codici di recupero.
6. L'utente entra con password + un nuovo TOTP o un codice di recupero.

## Il mio account

Modifiche della password, sostituzione dell'app MFA e rigenerazione dei
codici di recupero sono sotto Il mio account. Richiedono conferma della
password e del secondo fattore. Se lo stesso TOTP è stato appena usato,
attendi il successivo (normalmente entro 30 secondi). La vecchia MFA resta
valida fino alla conferma della nuova. Le modifiche delle credenziali
invalidano le altre sessioni; la modifica MFA invalida i vecchi recovery code.

## Reset, disabilitazione, cambio ruolo

L'amministratore può disabilitare/riabilitare account, modificarne il ruolo e
emettere un reset delle credenziali per altri utenti. Non può disabilitare,
demansionare o resettare il proprio account dalla gestione utenti.
Il reset blocca immediatamente vecchia password/MFA e tutte le sessioni.
Il codice di reset dura un'ora. Il destinatario imposta nuova password, MFA
e recovery code da enroll.php. Se scade o viene annullato, l'account resta
bloccato fino a un nuovo reset completato. Gli agent già associati restano
validi; i codici di pairing ancora pendenti dell'account coinvolto sono annullati.

## Recupero amministratore senza accesso

Se manca un altro amministratore, nella pagina di login scegli
«Recupero amministratore». Scarica il file di prova e caricalo via FTPS/SFTP
in private (non in public). Mantieni aperta la stessa sessione; la prova
dura 15 minuti. Inserisci l'email amministratore e genera il codice reset,
che permette di configurare nuove credenziali da enroll.php entro un'ora.
Il file viene consumato e rimosso; rimuovi manualmente eventuali file
scaduti. Il controllo dell'hosting è una credenziale di massima fiducia:
custodisci le credenziali FTPS e il backup cifrato di config.php. Verifica
che private sia protetta e che il file possa essere rimosso dal processo PHP.
Non è previsto reset pubblico via email o accesso senza secondo fattore.

## Collaudo
Usa un database di test per verificare inviti, ruoli, cambio password, reset,
MFA, revoca sessioni e recupero amministratore prima della produzione.
