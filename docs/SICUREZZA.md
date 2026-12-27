# Sicurezza e perimetro alpha

Misure implementate nel sorgente, da verificare su Aruba:
- HTTPS obbligatorio (server), validazione TLS predefinita Windows (agent),
  HSTS, CSP locali, anti-frame, no-store, same-site Strict, HttpOnly, Secure.
- Password più TOTP obbligatorio; seed TOTP AES-256-GCM, app_key separata dal
  DB; TOTP RFC 6238, finestra ±1 step, contatore last_totp in transazione
  per prevenire riutilizzo. Recupero con 10 codici casuali monouso.
- Login rate limit per IP e per email, pairing rate limit per IP, CSRF,
  sessioni rigenerate e timeout 30 min inattività / 8 h assoluto.
  L'aggiornamento automatico della dashboard non rinnova l'inattività.
- Pairing e revoca transazionali, token 256 bit hash SHA-256 in database.
- Query parametrizzate, HTML escaping, payload API validati, registro
  senza credenziali; nessuna chiave di default, nessun accesso anonimo ai dati.
- DPAPI CurrentUser sul PC; nessun ascolto inbound, niente comandi remoti.

Limiti e decisioni da convalidare:
- Alpha a **singolo amministratore / singola organizzazione**, più postazioni.
  Non creare account multipli direttamente con query SQL.
- TOTP non è resistente al phishing in tempo reale; passkey/WebAuthn,
  gestione identità e recupero amministrativo controllato sono futuri.
- QR TOTP generato nel browser da asset JavaScript locale, oppure inserimento manuale; il seed non viene inviato a terzi.
- Wizard DB protetto da prova di scrittura FTP monouso e CSRF; config privato scritto in modo atomico, setup bloccato dopo il primo amministratore.
- Per un amministratore bloccato non esiste ancora flusso di reset/reset MFA.
- I limiti dei tentativi sono finestre fisse, non protezione DDoS;
  protezione perimetrale e monitoraggio dipendono da Aruba. Il registro e
  i pairing scaduti vanno curati con politica di retention prima della produzione.
- L'agent può essere compromesso da processi eseguiti con lo stesso account;
  la revoca invalida il token sul server, non blocca un PC compromesso.
- L'agent e l'installer non sono firmati. Nessun test di penetrazione effettuato.
- Le istruzioni e le soglie sono proposte tecniche iniziali, non una certificazione.
- L'installazione in sottodirectory richiede prova che tutti i file privati
  siano negati da Apache; preferire directory fuori document root.

Riferimenti tecnici:
- RFC 6238: https://www.rfc-editor.org/rfc/rfc6238
- OWASP MFA: https://cheatsheetseries.owasp.org/cheatsheets/Multifactor_Authentication_Cheat_Sheet.html
- PHP session security: https://www.php.net/manual/en/session.security.ini.php
- PHP password_hash: https://www.php.net/manual/en/function.password-hash.php
