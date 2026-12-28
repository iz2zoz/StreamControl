# Release 0.1.1 alpha

- Icona originale ICO multi-risoluzione, taskbar, area di notifica, installer.
- Preferenze locali, partenza automatica al login e background indipendenti.
- Installer web con prova di controllo hosting via file monouso FTP, modulo
  MySQL e generazione crittografica delle chiavi lato PHP.
- QR TOTP locale (QRCode for JavaScript, MIT; licenze in public/assets).
- Config esistente non modificato dall'aggiornamento; nessuna modifica schema,
  API o DPAPI. Aggiornamento documentato.
- CI verifica due modalità di inizializzazione (wizard e procedura manuale),
  riconosce proof/sessione, installazione protetta, QR e compatibilità.
- Artefatti intermedi conservati per 7 giorni.

Eseguito in locale: test JavaScript URI/QR, decodifica indipendente con zbar,
parsing Python/XML/YAML, scansione strutturale PHP e C#, verifica ICO e ZIP.
Non eseguito: test effettivo PHP/MySQL, build .NET e Inno Setup, avvio di
Windows o deployment Aruba. La CI deve essere eseguita sul repository GitHub.
