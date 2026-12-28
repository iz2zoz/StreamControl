# 0.1.2 alpha

Gestione utenti e credenziali con migrazione additiva automatica, mantenimento
del primo amministratore, ruoli e controlli server-side, inviti/reset monouso
con hash dei codici, rotazione credenziali e invalidazione delle sessioni,
registro degli interventi sugli account, recupero amministratore via prova
di controllo hosting. Nessuna dipendenza da SMTP.

La versione dell'agent/installer viene allineata al rilascio, senza modifiche
al protocollo. Le build e gli artifact sono identificati dalla versione 0.1.2.

Test di integrazione estesi e test specifico della migrazione inclusi nel
workflow GitHub Actions. Prima di utilizzare il rilascio, verificare che
l'intero workflow abbia avuto esito positivo e completare il collaudo.
In preparazione locale non sono disponibili PHP/MySQL e .NET: la release
non è dichiarata collaudata su Aruba o Windows.
