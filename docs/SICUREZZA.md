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
- Ruoli con autorizzazione server-side; inviti e reset con token casuali da
  256 bit conservati come hash e consumati in transazione; conferma MFA
  per le operazioni sensibili e invalidazione delle sessioni via auth_version.
- DPAPI CurrentUser sul PC; nessun ascolto inbound nell'agent. WebSocket OBS solo verso localhost,
  password separata protetta da DPAPI. Quattro comandi remoti enumerati con
  consenso locale, controlli per ruolo e stato, nessun comando arbitrario.
  La consegna è al massimo una volta; risultato incerto se manca conferma.

