-- =============================================================================
-- PALMARE — richiesta all'amministratore di db.example.com
--
-- Due interventi sulle utenze applicative del VPS 203.0.113.10, entrambi con
-- lo stesso scopo: fare in modo che le applicazioni raggiungano il gestionale
-- SOLO attraverso la rete privata WireGuard, dove il VPS si presenta come
-- 10.10.0.4, e non più da Internet.
--
--   A) inventario_app  — spostata da 203.0.113.10 a 10.10.0.4
--   B) prodotto_app    — nuova, di sola lettura, solo su 10.10.0.4
--
-- Cosa NON viene toccato: l'utenza generale app_generale, che ha già i
-- permessi su entrambi gli indirizzi e resta com'è — serve come via di
-- emergenza per l'applicazione di cassa, l'unica che non può stare ferma se
-- il tunnel WireGuard cade.
--
-- Perché: oggi il traffico verso db.example.com attraversa Internet in
-- chiaro (il server ha have_ssl = DISABLED, quindi la cifratura TLS non è
-- negoziabile). Passando da WireGuard il traffico è cifrato dal tunnel. Le
-- applicazioni Palmare già in uso sullo stesso host usano 10.10.0.2 in questo modo.
--
-- Verificato il 30 agosto 2026: db.example.com e 10.10.0.2 sono lo stesso
-- server (stesso hostname, stesso server_id) e la latenza è identica.
--
-- Testato su MariaDB 10.11.13, eseguendo l'intero file su un server pulito.
-- =============================================================================


-- -----------------------------------------------------------------------------
-- 0) PRIMA DI TUTTO: la password della nuova utenza del punto B).
--
-- Va scelta da te ed è l'unica cosa che dovrai comunicarci.
--
-- Questo blocco è messo in testa apposta: se la riga qui sotto non viene
-- modificata, lo script si ferma QUI senza aver toccato nulla, con l'errore
--
--   ERROR 1644 (45000): FERMARSI: impostare la password nella riga SET @pw,
--                       poi rieseguire
--
-- È una precauzione presa dopo che uno script gemello, il 29 agosto, è stato
-- eseguito con il segnaposto ancora al suo posto: l'utenza è rimasta con una
-- password scritta in un file pubblico finché non ce ne siamo accorti.
-- -----------------------------------------------------------------------------

-- ⚠️ QUESTO FILE È VERSIONATO: la riga SET @pw qui sotto deve restare NULL.
-- Chi prepara la richiesta sostituisce la password in una COPIA da inoltrare,
-- non qui. Il 30 agosto 2026 le password reali sono finite in questo file
-- proprio così, ed erano a un commit dall'entrare nella storia del repository.
SET @pw = NULL;   -- <<<<<< SOSTITUIRE IN UNA COPIA: SET @pw = 'password-generata-qui';

SET @guardia = IF(@pw IS NULL OR @pw = '',
                  "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FERMARSI: impostare la password nella riga SET @pw, poi rieseguire'",
                  'DO 0');
PREPARE controllo FROM @guardia;
EXECUTE controllo;
DEALLOCATE PREPARE controllo;


-- -----------------------------------------------------------------------------
-- A) INVENTARIO — sposta l'utenza esistente sull'indirizzo WireGuard
--
-- RENAME USER sposta l'account CON i suoi privilegi e la sua password: non
-- serve conoscerla né ricrearla, e nulla va comunicato a nessuno. In una sola
-- operazione l'accesso da Internet sparisce e quello da WireGuard compare.
--
-- Stato di partenza atteso:
--   GRANT USAGE ON *.* TO `inventario_app`@`203.0.113.10`
--   GRANT SELECT, UPDATE (`codice_EAN`) ON `gestionale`.`merci`
--       TO `inventario_app`@`203.0.113.10`
-- -----------------------------------------------------------------------------

RENAME USER 'inventario_app'@'203.0.113.10'
         TO 'inventario_app'@'10.10.0.4';


-- -----------------------------------------------------------------------------
-- B) PRODOTTO — nuova utenza di SOLA LETTURA
--
-- Serve all'app di consultazione della scheda articolo
-- (prodotto.example.com), che è PUBBLICA e senza autenticazione: chiunque
-- da Internet può interrogarla. Oggi si collega con app_generale, cioè con
-- permesso di scrittura su tutto il gestionale — clienti, ordini e tessere
-- compresi. Non è sfruttabile allo stato attuale del codice (sole letture,
-- query parametrizzate), ma è un'esposizione che non ha ragione di esistere.
--
-- Le nove tabelle qui sotto sono esattamente quelle unite dalla query della
-- scheda articolo, verificate una per una. Non ce n'è una decima.
--
-- Usa la password impostata al punto 0). QUOTE() la racchiude e protegge da
-- apostrofi o barre rovesciate, così qualunque password scelta funziona.
--
-- Se preferisci il SQL semplice, va benissimo eseguire a mano
--   CREATE USER 'prodotto_app'@'10.10.0.4' IDENTIFIED BY 'la-tua-password';
-- e saltare direttamente ai GRANT.
-- -----------------------------------------------------------------------------

SET @sql = CONCAT("CREATE USER 'prodotto_app'@'10.10.0.4' IDENTIFIED BY ", QUOTE(@pw));
PREPARE crea FROM @sql;
EXECUTE crea;
DEALLOCATE PREPARE crea;
SET @pw = NULL, @sql = NULL, @guardia = NULL;

GRANT SELECT ON `gestionale`.`merci`                   TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`extmerci`                TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`tipoMerce`               TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`classificazioneArticoli` TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`fornitori`               TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`produttori`              TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`materiali`               TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`condizione`              TO 'prodotto_app'@'10.10.0.4';
GRANT SELECT ON `gestionale`.`aliquotaiva`             TO 'prodotto_app'@'10.10.0.4';

FLUSH PRIVILEGES;


-- -----------------------------------------------------------------------------
-- VERIFICA — l'esito atteso è scritto accanto a ogni riga.
-- -----------------------------------------------------------------------------

-- 1) Riepilogo: devono comparire esattamente due righe, entrambe su
--    10.10.0.4, e nessuna su 203.0.113.10.
SELECT
    CONCAT(user, '@', host) AS utenza,
    IF(host = '10.10.0.4', 'ok', '>>> ATTENZIONE: raggiungibile da Internet') AS esito
FROM mysql.user
WHERE user IN ('inventario_app', 'prodotto_app')
ORDER BY user;

-- 2) L'inventario deve avere SELECT sull'anagrafica e UPDATE sulla SOLA
--    colonna codice_EAN — gli stessi privilegi di prima del trasferimento.
SHOW GRANTS FOR 'inventario_app'@'10.10.0.4';

-- 3) Il prodotto deve avere USAGE più i nove SELECT, e nient'altro: nessun
--    INSERT, UPDATE o DELETE, e nessun riferimento a "vendite".
SHOW GRANTS FOR 'prodotto_app'@'10.10.0.4';


-- =============================================================================
-- NOTE PER IL COORDINAMENTO
--
-- L'intervento A) è immediato: nell'istante in cui viene eseguito, l'app di
-- inventario smette di funzionare finché non cambiamo l'indirizzo del
-- database dalla nostra parte. Sono pochi minuti e riguarda solo l'inventario,
-- non la cassa: avvisaci quando hai eseguito e procediamo subito.
--
-- Nulla di quanto sopra tocca l'utenza app_generale né i dati: non ci sono
-- INSERT, UPDATE o DELETE su alcuna tabella del gestionale.
--
-- Da comunicarci al termine: la password scelta al punto B).
-- =============================================================================
