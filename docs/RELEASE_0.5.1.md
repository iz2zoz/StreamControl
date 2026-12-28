# StreamControl 0.5.1 Alpha — Cataloghi modelli YouTube

Aggiornamento solo webapp dalla 0.5.0; l'agent rimane 0.5.0. Nessuna modifica
al database, al cron, ad OAuth o alle associazioni delle regie.

## Aggiornamento

1. Esegui backup di file e database, a dirette ferme.
2. Sovrascrivi i file distribuiti in webapp/public e webapp/private senza
   cancellare private/config.php. Carica anche il nuovo endpoint
   youtube_catalogs.php, la nuova libreria privata e lo script JavaScript.
3. Ricarica la pagina YouTube e controlla la versione 0.5.1 nel footer.
   Non occorre ricompilare o reinstallare gli agent già alla 0.5.0.

## Correzione

Il cambio di canale o regia invalida subito chiavi, playlist, profili OBS
e conferma di mappatura; il modulo richiede il catalogo esatto al database
senza ricaricare la pagina. Le risposte superate vengono ignorate.
La lettura utilizza gli inventari già sincronizzati (nessuna chiamata a Google).
Se mancano chiavi/profili o la richiesta fallisce, il salvataggio rimane
bloccato. Ricarica cataloghi consente di riprovare.
Il server verifica inoltre la firma del catalogo corrente e l'appartenenza
delle singole opzioni: un modulo precedente o una scelta incoerente viene
rifiutato, anche senza JavaScript. I modelli esistenti non vengono modificati:
verifica manualmente quelli creati prima della correzione.

## Collaudo

- Alterna due canali e due regie: i tre menu devono mostrare esclusivamente
  i cataloghi della coppia selezionata.
- Cambia rapidamente selezione e controlla che non riappaiano risultati vecchi.
- Scegli una regia senza profili o un canale senza chiavi: prova di blocco.
- Compila titolo, descrizione e miniatura e cambia canale/regia: i campi
  indipendenti devono rimanere intatti; la mappatura va confermata nuovamente.
- Crea un modello privato con cataloghi coerenti.
