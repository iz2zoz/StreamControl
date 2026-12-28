# Release 0.1.0 alpha — sviluppo

Prima versione di sorgente. Contenuto: bootstrap PHP/MySQL, setup protetto,
MFA TOTP, dashboard, pairing e heartbeat, agent WPF .NET 10, CI e installer
Inno Setup da compilare. Il progetto non modifica YouTube Live Manager.

Verifiche eseguite nell'ambiente di preparazione:
- JavaScript: controllo sintattico Node.
- Python: compilazione sintattica script test.
- XAML, csproj e YAML: parsing strutturale.
- Controlli di packaging, verifica assenza di config reale e controllo ZIP.
- Revisione statica dei sorgenti.

Non eseguito: php -l, test PHP, integrazione MySQL, build WPF, installer,
test di sicurezza o collaudo HTTPS Aruba. PHP/MySQL/.NET non sono installati
nell'ambiente di preparazione. GitHub Actions è predisposto ma non è stato
eseguito. Nessun binario Windows è dichiarato compilato.
I file di esempio non contengono credenziali reali.
