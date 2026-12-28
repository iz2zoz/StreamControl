# StreamControl 0.6.0 Alpha — Output e sorgenti in Regia live

Questa release aggiorna sia la webapp sia l'agent Windows alla 0.6.0.
Non richiede una nuova migrazione del database né una nuova associazione
delle regie, una nuova autorizzazione Google o modifiche al cron.

## Aggiornamento dalla 0.5.2

1. A dirette ferme, esegui il backup dei file, del database e delle impostazioni locali.
2. Sovrascrivi i file distribuiti di webapp/public e webapp/private (non
   cancellare private/config.php, assets/custom.css o le immagini personali).
3. Carica i sorgenti nel repository GitHub, inclusa .github, compila tramite
   Actions e verifica che tutti i job siano verdi.
4. Chiudi l'agent precedente anche dall'area di notifica, aggiorna con il
   nuovo installer/portabile e riaprilo con lo stesso account Windows.
   Conserva dati locali, associazione, cache e palinsesto.
5. Verifica 0.6.0 sia nella webapp sia nella finestra dell'agent.

## Nuovi comandi

In Regia live, il pannello Output OBS consente avvio e arresto dello streaming e
della registrazione, con conferma ed esito verificato. Il file di registrazione
è locale sul PC OBS, nel formato e percorso già configurati in OBS. Lo stato
streaming riportato è quello dell'encoder OBS e non garantisce da solo la
pubblicazione della diretta su YouTube.

In Controllo OBS dell'agent ci sono anche i pulsanti locali di registrazione.
Per abilitare i comandi via web, nella configurazione OBS dell'agent attiva
il controllo remoto generale e salva i nuovi consensi espliciti:
- Registrazione remota.
- Visibilità sorgenti remota (richiede anche il consenso allo switching).

Entrambi i nuovi consensi sono disattivati inizialmente. I comandi streaming
usano il consenso generale già presente. Un utente con ruolo sola lettura
non può eseguire azioni.

## Sorgenti

La pagina Regia live elenca gli elementi diretti delle scene correnti Program
e, se Studio Mode è attivo, Preview. Ogni pulsante mostra lo stato e consente
di mostrare/nascondere il corrispondente elemento, come l'occhio in OBS.
Un gruppo o una scena annidata è controllabile come elemento della scena
principale, non nei singoli elementi interni. Il comando usa nome scena,
ID elemento e stato precedente: un contesto cambiato viene rifiutato.
Le liste non sono disponibili se OBS è irraggiungibile, manca il consenso
locale o la lista supera il limite di 64 elementi per scena/24 KB complessivi.

Non modifica la configurazione della sorgente, non ne cambia il volume e non
rappresenta un comando mute/unmute audio. In Studio Mode una modifica alla
stessa scena condivisa può anche essere visibile in Program. Advanced Scene
Switcher o un operatore locale possono successivamente cambiare lo stato.

## Convivenza con il palinsesto

Start/stop streaming e registrazione manuali sono bloccati se la regia è
riservata dal palinsesto o se una fase automatica è prevista entro 60 secondi
con scheduler attivo. I comandi di visibilità seguono la stessa finestra di
sicurezza già prevista per lo switching: consentiti nel tratto stabile di
una live pianificata, non a ridosso di una fase automatica. Il palinsesto
mantiene la proprietà della diretta. Non viene introdotta una pianificazione
autonoma della registrazione.

I nuovi comandi rapidi scadono dopo 15 secondi se non eseguiti. Non vengono
reinviati automaticamente: in caso di esito incerto controlla lo stato di OBS
prima di chiedere un nuovo comando.

## Collaudo

- Verifica la CI GitHub, in particolare i test OBS, scheduler e integrazione.
- Usa una regia di prova e un canale privato/non in elenco.
- Con scheduler libero, prova start/stop registrazione e controlla che il
  file sia stato scritto; prova start/stop streaming.
- Apri Studio Mode, prova una sorgente di Preview e verifica il risultato.
  Poi prova una sorgente in Program e controlla il monitor.
- Disattiva i nuovi consensi e verifica il rifiuto dei relativi comandi web.
- Prova due elementi omonimi e un cambio scena prima di un comando.
- Durante un evento pianificato verifica che gli output manuali siano
  bloccati e che la visibilità funzioni solo nella finestra di sicurezza.
- Verifica il layout da tablet e telefono.

Il collaudo con OBS reale e Windows resta necessario prima della produzione.
