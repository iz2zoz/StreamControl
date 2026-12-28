# StreamControl 0.5.2 Alpha — Personalizzazione grafica

Aggiornamento solo webapp dalla 0.5.1; Windows Agent invariato alla 0.5.0.
Non occorre modificare database, OAuth, MFA, cron o associazioni regie.

## Aggiornamento

Esegui un backup di file e database. A dirette ferme, sovrascrivi i
file distribuiti di webapp/public e webapp/private, conservando
private/config.php. Carica anche la nuova libreria theme.php e theme.css.
Non cancellare immagini locali o assets/custom.css. Ricarica la pagina
e verifica la versione 0.5.2 nel footer. Non serve aggiornare l'agent.

## Immagini

Copia i file desiderati via FTP in webapp/public/assets/images/:

| Nome esatto | Risoluzione consigliata | Uso |
| --- | --- | --- |
| login-bg.webp | 2560 × 1440 | Accesso e altre pagine non autenticate, orizzontale |
| login-bg-mobile.webp | 1080 × 1920 | Pagine non autenticate, orientamento verticale |
| dashboard-bg.webp | 2560 × 1440 | Tutta l'app autenticata, orizzontale |
| dashboard-bg-mobile.webp | 1080 × 1920 | Tutta l'app autenticata, orientamento verticale |
| logo.png | 128 × 128, trasparente | Simbolo nel menu, facoltativo |

Sono risoluzioni suggerite, non obbligatorie. Comprimi le immagini WebP
(preferibilmente entro 400–600 KB ciascuna). Usa soggetti centrali,
senza testo sovrapposto: lo sfondo copre il viewport e può essere ritagliato.
Se manca un'immagine verticale, quella orizzontale è usata anche in verticale.
Se mancano entrambe, rimane lo sfondo standard. Non ci sono richieste a
file inesistenti. Il logo sostituisce solo il simbolo, non il testo StreamControl.

## CSS personalizzato facoltativo

Il foglio theme.css contiene la logica standard. Per modificare opacità,
posizione del ritaglio o colori copia assets/custom.example.css in
assets/custom.css e modifica la copia. Viene caricato dopo gli altri fogli.
Non occorre creare custom.css per usare gli sfondi. Il file custom.css e
le immagini personali non sono presenti negli archivi standard:
conservarli durante l'aggiornamento; non usare un mirror FTP con cancellazione.
Per includere le immagini nel proprio pacchetto GitHub basta aggiungerle al
repository in assets/images/. Solo custom.css è ignorato da Git per default;
puoi aggiungerlo volontariamente con git add -f.

## Responsive

Le pagine usano già viewport mobile, griglie adattive, navigazione che va
a capo e contenitori di tabella scorrevoli. Questa versione aumenta l'area
toccabile dei controlli e migliora la disposizione di intestazioni e dettagli OBS.
Il collaudo visivo su tablet e telefoni reali rimane da eseguire.

## CI fix1

La prima esecuzione dei test 0.5.1 (wizard/legacy) si fermava all'inizio
del collaudo del palinsesto: il precedente test switching aveva aggiornato
correttamente il catalogo OBS con altri profili, rendendo non valido il
profilo della fixture dello scheduler. Il fix1 aggiorna solo
tests/integration.py: verifica il rifiuto del profilo obsoleto, ricrea il
catalogo offline con profilo e raccolta espliciti e continua il collaudo.
I test del tema ora tollerano anche le immagini personalizzate presenti
nel repository senza modificarle. Nessun aggiornamento della webapp o
dell'agent è necessario per chi ha già installato la 0.5.2.
