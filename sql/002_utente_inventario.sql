-- =============================================================================
-- Utente MariaDB dedicato a INVENTARIO (inventario.example.com)
--
-- !! DA FAR ESEGUIRE ALL'AMMINISTRATORE DI db.example.com !!
--
-- L'utenza applicativa "app_generale" NON può eseguire questo script:
--
--     GRANT USAGE ON *.* TO `app_generale`@`203.0.113.10`
--     GRANT ALL PRIVILEGES ON `gestionale`.* TO `app_generale`@`203.0.113.10`
--
-- Può tutto dentro "gestionale", ma CREATE USER è un privilegio globale
-- e GRANT richiede WITH GRANT OPTION: non ha né l'uno né l'altro.
--
-- Finché questo utente non esiste, INVENTARIO gira con le credenziali di
-- VENDITE (vedi .env, sezione INVENTARIO): l'applicazione funziona in modo
-- identico, ma il confine "legge e basta, tranne codice_EAN" vive solo nel
-- codice PHP invece che nei permessi del database. Per passare all'utente
-- dedicato bastano poi due righe di .env e un riavvio del container.
--
-- -----------------------------------------------------------------------------
-- Perché esiste: l'applicazione di inventario legge l'anagrafica e assegna un
-- codice EAN mancante, e NON deve poter fare nient'altro sul gestionale — né
-- registrare vendite, né toccare la giacenza. Quel confine, se vive solo nel
-- codice PHP, dipende da chi lo modificherà in futuro. Qui invece è imposto
-- dal database: anche un bug, un merge sbagliato o una chiamata diretta
-- all'API si fermano contro un permesso che non c'è.
--
-- Il privilegio di UPDATE è di COLONNA, non di tabella: MariaDB lo supporta
-- nativamente ed è ciò che rende impossibile un UPDATE su "esistente" pur
-- lasciando passare quello su "codice_EAN".
--
-- L'host è quello del VPS che esegue lo stack (stessa restrizione già in uso
-- per app_generale), non '%': l'applicazione si connette solo da lì.
--
-- ATTENZIONE ALLA PASSWORD. La riga IDENTIFIED BY qui sotto contiene un
-- segnaposto, e questo file è versionato: chiunque legga il repository lo
-- conosce. Il 29 agosto 2026 lo script è stato inoltrato ed eseguito alla
-- lettera, segnaposto compreso — l'utenza è rimasta con quella password
-- finché non ce ne siamo accorti. Ha retto solo perché l'account è vincolato
-- all'IP del VPS.
--
-- Chi esegue questo script DEVE sostituire il segnaposto con una password
-- generata, e comunicarla a chi gestisce il .env dell'applicazione. In
-- alternativa, se lo script è già stato eseguito così com'è, la password si
-- corregge SENZA bisogno dell'amministratore — un account può sempre
-- cambiare la propria:
--
--   mariadb -h db.example.com -u inventario_app -p \
--       -e "SET PASSWORD = PASSWORD('<quella-del-.env>');"
--
-- STATO DI QUESTA INSTALLAZIONE: utente creato il 29 agosto 2026, privilegi
-- verificati, password allineata a INVENTARIO_DB_PASSWORD del .env.
--
-- ⚠️  L'INDIRIZZO È CAMBIATO. Il 30 agosto sql/004_utenze_wireguard.sql ha
-- spostato questa utenza da 203.0.113.10 (Internet) a 10.10.0.4 (WireGuard),
-- conservandone password e privilegi. Rieseguire questo file ricreerebbe
-- l'accesso da Internet che il 004 ha tolto: non farlo.
-- =============================================================================

CREATE USER IF NOT EXISTS 'inventario_app'@'203.0.113.10'
    IDENTIFIED BY 'SOSTITUIRE-CON-UNA-PASSWORD-GENERATA';

-- Lettura dell'anagrafica: descrizione, prezzo, EAN e giacenza dell'articolo
-- scansionato. La giacenza serve come termine di paragone del conteggio e
-- viene solo mostrata.
GRANT SELECT ON `gestionale`.`merci` TO 'inventario_app'@'203.0.113.10';

-- L'unica scrittura concessa: il codice EAN mancante, sulla sola colonna.
GRANT UPDATE (`codice_EAN`) ON `gestionale`.`merci` TO 'inventario_app'@'203.0.113.10';

FLUSH PRIVILEGES;

-- -----------------------------------------------------------------------------
-- Verifica (deve elencare esattamente i due GRANT qui sopra, più USAGE, e
-- nessun riferimento alla tabella "vendite"):
--
--   SHOW GRANTS FOR 'inventario_app'@'203.0.113.10';
--
-- Controprova, da eseguire CON QUELL'UTENTE. Le prime due devono fallire, le
-- ultime due riuscire. Il "WHERE 1=0" rende le prove innocue: il controllo
-- dei privilegi di colonna avviene comunque, prima di toccare qualsiasi riga.
--
--   UPDATE merci SET esistente = esistente WHERE 1=0;   -- atteso: ERROR 1143
--   SELECT * FROM vendite LIMIT 1;                      -- atteso: ERROR 1142
--   SELECT codice_merce FROM merci LIMIT 1;             -- atteso: OK
--   UPDATE merci SET codice_EAN = codice_EAN WHERE 1=0; -- atteso: OK, 0 righe
--
-- Eseguita il 29 agosto 2026 con questi esiti esatti.
-- -----------------------------------------------------------------------------
