# Agent Windows 0.3.0

## Esecuzione / associazione
Target Windows 10/11 x64 compatibile con .NET 10. Questa alpha è una normale
applicazione WPF per l'utente interattivo, non un servizio Windows.
Non è necessario aprire porte nel firewall: si collega via HTTPS in uscita.
Controllo OBS locale e remoto opzionale, vedi GESTIONE_OBS.md.

1. Compila il progetto o scarica l'artefatto compilato da GitHub Actions.
2. Avvia `StreamControl.Agent.exe` dalla cartella portabile oppure l'installer
   `StreamControl-Agent-0.3.0-win-x64-setup.exe` se la build è riuscita.
3. Nella webapp, generare un codice di associazione (validità 10 minuti).
4. Nell'agent, inserire l'URL HTTPS (directory pubblica, non index.php),
   incollare il codice monouso e premere **Associa postazione**.
5. La schermata mostra la regia assegnata e l'esito del contatto.
   La webapp deve mostrare Online, hostname e versione.
6. Nel pannello Impostazioni applicazione puoi abilitare l'avvio automatico al
   login e l'avvio senza finestra. Se abiliti anche la chiusura/minimizzazione
   in tray il processo continua a funzionare quando nascondi la finestra.
   Per terminare gli heartbeat, usa «Esci dall'agent». Non è un servizio:
   alla disconnessione dell'utente il processo si chiude.
7. Riavviare l'applicazione: riprende la stessa associazione senza nuovo codice.
   Le credenziali sono protette con DPAPI legata all'utente Windows e salvate in
   `%LOCALAPPDATA%\StreamControl\agent.dat`. Non copiarle su altri PC o utenti.

**Scollega in locale** elimina la copia delle credenziali, non revoca
quella remota. Revocare anche la regia sulla dashboard, poi generare un nuovo
codice se desiderato. La revoca blocca ulteriori heartbeat. Se la risposta
di pairing si perde prima del salvataggio, può essere creata una postazione
orfana: revocarla dalla dashboard e ripetere l'associazione.

## Aggiornamento da versioni precedenti
Vedi [AGGIORNAMENTO_0.3.0.md](AGGIORNAMENTO_0.3.0.md). Prima di aggiornare
chiudi completamente l'agent, anche dalla tray. Il file credenziali è invariato.

## Compilazione locale (PC Windows)
Installa .NET 10 SDK x64 e, per l'installer, Inno Setup 6.
Da PowerShell, nella root del repository:

```powershell
dotnet restore agent/StreamControl.Agent/StreamControl.Agent.csproj
dotnet build agent/StreamControl.Agent/StreamControl.Agent.csproj -c Release
dotnet publish agent/StreamControl.Agent/StreamControl.Agent.csproj -c Release -r win-x64 --self-contained true -o dist/agent
& "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe" installer/StreamControlAgent.iss
```

La pubblicazione self-contained include il runtime .NET: conservare tutti
i file nella cartella dist/agent (non copiare soltanto l'EXE). L'installer
include tale cartella e installa per utente, senza privilegi amministrativi.
Output installer: dist/installer/.

L'installer e l'agent sono inizialmente non firmati. Windows può segnalare
un autore non verificato; prima di una distribuzione estesa occorre
firmarli e definire una strategia di aggiornamento. Non disattivare
SmartScreen o altre protezioni per distribuire la build.

## Compilazione GitHub Actions
Importare la root del sorgente nel repository privato StreamControl.
Il file .github/workflows/ci.yml deve essere presente (directory nascosta).
Da Actions → StreamControl CI → Run workflow (oppure al primo push),
il job Windows pubblica gli artefatti portable e installer quando la build
ha successo. Il job web esegue lint, test PHP e integrazione MySQL.
Scaricare solo artefatti di una run verde; se il job non passa, conservare
il log e correggere prima di installare.

Nessun token GitHub/YouTube è richiesto nei sorgenti o nella pipeline.

La scheda Setup contiene associazione, configurazione OBS, preferenze e consenso Multiview.
Vedi [guida Multiview e catalogo](AGGIORNAMENTO_0.3.0.md).

Il palinsesto locale è gestito da SQLite per regia. Vedi [aggiornamento e collaudo scheduler](AGGIORNAMENTO_0.3.0.md).
