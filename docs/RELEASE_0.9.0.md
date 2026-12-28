# StreamControl 0.9.0 alpha — Mixer audio remoto

## Aggiornamento

Aggiornare tutti i file della webapp, preservando la configurazione installata
(`webapp/private/config.php`), le miniature, eventuali immagini e
`webapp/public/assets/custom.css`. Effettuare prima un backup di database e file.
Non serve rifare il setup, riassociare le regie o riautorizzare YouTube.
La versione riutilizza le tabelle OBS esistenti: nessuna nuova migrazione SQL.
Poi installare l'agent 0.9.0 sulle postazioni che devono usare il mixer
(artifact GitHub Actions dopo CI verde). Chiudere prima l'agent, non OBS.
Non aggiornare durante una diretta o quando è imminente un evento del palinsesto.

## Impostazioni agent

- Controllo OBS → Configurazione OBS: mantenere attivo il controllo remoto generale
  e lo switching remoto. Spuntare anche «Consenti mixer audio remoto: livelli,
  mute e volume (richiede switching)» e salvare. Per impostazione predefinita
  il nuovo consenso è disattivato, anche aggiornando da versioni precedenti.
- OBS WebSocket 5.x con autenticazione resta accessibile esclusivamente tramite
  il collegamento locale dell'agent. Non aprire la porta verso Internet.
- «Disattiva solo mixer remoto» è disponibile anche durante una diretta e conserva lo switching.
  «Disattiva solo switching remoto» o «Disattiva controllo remoto» revoca anche
  il mixer. Un comando già inviato a OBS non può essere ritirato.

## Regia live

Selezionare la regia desiderata. Nella sezione Mixer audio OBS si vedono
le sorgenti che rispondono alle richieste OBS di volume e mute, comprese
quelle non presenti nella scena corrente. Non è un elenco di singole istanze
di scena: l'audio di una sorgente condivisa viene modificato ovunque essa
sia usata. Le sorgenti senza audio o non supportate non vengono offerte.
Il catalogo è limitato a 96 input OBS complessivi e 32 input audio gestibili;
se eccede i limiti o non può essere verificato in tempo, il mixer risulta
indisponibile, senza bloccare il controllo base di OBS.

- **OBS: ... dB** è il valore del fader osservato, non il livello del segnale.
- **Picco ... dBFS** è il massimo dei canali audio durante un breve
  campionamento locale. Il fader permette valori da -100 a +26 dB, secondo
  l'intervallo API OBS. Il valore -100 dB rappresenta il fondo scala del
  controllo; Mute disattiva esplicitamente la sorgente senza cambiare il fader.
- Usare il cursore e poi Applica per inviare un valore assoluto. Mute/Riattiva
  richiedono conferma. Nessun comando durante il trascinamento del cursore.
- Il picco è indicativo, aggiornato con il polling del pannello (normalmente
  intorno a 3 s, più ritardi di sincronizzazione). Picco — significa che OBS non
  ha consegnato un campione valido, non che il segnale sia certamente silenzioso.
  Non è un meter da usare per il mix in tempo reale; non viene trasmesso audio.
- L'agent campiona solo mentre una pagina Regia live seleziona quella macchina
  e il consenso è presente. Nessun flusso continuo di eventi audio su Aruba.
- Gli utenti in consultazione possono vedere i livelli ma non modificarli.
  I comandi conservano gli stessi controlli di sicurezza dello switching:
  sessione MFA, ruolo, CSRF, scadenza breve, coda unica, non ripetizione.
  Vengono ricontrollati raccolta, contesto scene, nome/UUID (se OBS lo restituisce),
  mute e fader attuali. Le fasi protette del palinsesto e le transizioni in
  corso sospendono il controllo; Advanced Scene Switcher non è disattivato.
- Una variazione locale o di scena annulla i comandi obsoleti. Se OBS modifica
  contemporaneamente una sorgente, controllare il valore verificato e lo
  storico: un esito incerto non comporta reinvii. Su OBS senza UUID si usa il
  nome della sorgente, insieme a raccolta, contesto e stato attuale.
- Agent precedenti non espongono il mixer. I comandi OBS già supportati
  continuano a funzionare.

## Collaudo

1. Con OBS aperto su una regia di prova e mixer non abilitato, verificare che
   il pannello non esponga comandi audio.
2. Abilitare il consenso, aprire Regia live e attendere alcuni heartbeat.
   Verificare che siano distinti segnale e fader; provare due sorgenti audio.
3. Provare appoggiare il fader a -15 dB e poi Applica: verificare su OBS,
   riportare al valore originale; provare Mute/Riattiva e verificare lo stato.
4. Muovere il fader in OBS mentre il browser ha un valore in preparazione:
   il browser deve scartare il valore obsoleto; il server/agent deve rifiutare
   eventuali richieste non più coerenti.
5. Con un utente di consultazione verificare che non possa modificare il mixer.
   Provare una transizione, un cambio raccolta e una regia offline.
6. Disabilitare il consenso tramite «Disattiva solo mixer remoto» durante
   una simulazione di palinsesto: il mixer deve diventare indisponibile,
   senza interrompere la diretta pianificata.
7. Verificare su desktop e tablet/mobile il layout; gli input sono nativi HTML.

Documentazione tecnica del protocollo: [OBS WebSocket 5.x](https://github.com/obsproject/obs-websocket/blob/master/docs/generated/protocol.md).
