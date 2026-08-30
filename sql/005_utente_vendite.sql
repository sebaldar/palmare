-- =============================================================================
-- PALMARE — richiesta all'amministratore di db.example.com
--
-- Utenza dedicata per l'applicazione di cassa (vendite.example.com), l'unica
-- delle tre rimasta a collegarsi con app_generale e quindi con ALL PRIVILEGES
-- sull'intero schema: anagrafica clienti, ordini web, tessere e coupon
-- compresi, di cui non ha alcun bisogno.
--
-- Completa il lavoro già fatto il 30 agosto con sql/004_utenze_wireguard.sql
-- per inventario e scheda articolo. Come quelle, l'utenza esiste solo su
-- 10.10.0.4, cioè raggiungibile unicamente attraverso il tunnel WireGuard.
--
-- NON toglie nulla: app_generale resta intatta. Serve ancora come via di
-- emergenza per la cassa se il tunnel dovesse cadere, ed è l'unica utenza che
-- conserva un accesso da Internet.
--
-- NESSUNA INTERRUZIONE. Questa è un'utenza nuova: la cassa continua a lavorare
-- con le credenziali attuali finché non passiamo alle nuove dalla nostra
-- parte, cosa che faremo a negozio chiuso. Al contrario del 004, che spostava
-- un'utenza esistente e fermava l'inventario per qualche minuto.
--
-- Testato su MariaDB 10.11 eseguendo l'intero file, e verificando poi con
-- quell'utenza la sequenza reale di una vendita.
-- =============================================================================


-- -----------------------------------------------------------------------------
-- 0) PRIMA DI TUTTO: la password.
--
-- Va scelta da te ed è l'unica cosa che dovrai comunicarci. Se la riga qui
-- sotto non viene modificata lo script si ferma QUI senza aver toccato nulla:
--
--   ERROR 1644 (45000): FERMARSI: impostare la password nella riga SET @pw,
--                       poi rieseguire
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
-- 1) L'utenza
-- -----------------------------------------------------------------------------

SET @sql = CONCAT("CREATE USER 'vendite_app'@'10.10.0.4' IDENTIFIED BY ", QUOTE(@pw));
PREPARE crea FROM @sql;
EXECUTE crea;
DEALLOCATE PREPARE crea;
SET @pw = NULL, @sql = NULL, @guardia = NULL;


-- -----------------------------------------------------------------------------
-- 2) I privilegi, ricavati dalle istruzioni SQL che l'applicazione esegue
--    davvero — non da una stima. Sono due sole tabelle.
--
--    merci   : legge l'articolo scansionato; scrive la giacenza quando vende
--              e il codice EAN quando manca. UPDATE di COLONNA: prezzo e
--              descrizione restano intoccabili.
--    vendite : legge la riga del giorno (SELECT ... FOR UPDATE), la incrementa
--              se esiste, la crea se è la prima vendita di quell'articolo
--              oggi. UPDATE di colonna su "numero": l'importo e la data di una
--              vendita già registrata non sono riscrivibili.
--
--    Nessun DELETE, da nessuna parte: l'applicazione non cancella mai nulla e
--    non deve poterlo fare nemmeno per errore.
-- -----------------------------------------------------------------------------

GRANT SELECT                            ON `gestionale`.`merci`   TO 'vendite_app'@'10.10.0.4';
GRANT UPDATE (`codice_EAN`, `esistente`) ON `gestionale`.`merci`   TO 'vendite_app'@'10.10.0.4';
GRANT SELECT, INSERT                     ON `gestionale`.`vendite` TO 'vendite_app'@'10.10.0.4';
GRANT UPDATE (`numero`)                  ON `gestionale`.`vendite` TO 'vendite_app'@'10.10.0.4';

FLUSH PRIVILEGES;


-- -----------------------------------------------------------------------------
-- VERIFICA
-- -----------------------------------------------------------------------------

-- Deve comparire una riga sola, su 10.10.0.4.
SELECT CONCAT(user, '@', host) AS utenza,
       IF(host = '10.10.0.4', 'ok', '>>> ATTENZIONE: raggiungibile da Internet') AS esito
FROM mysql.user WHERE user = 'vendite_app';

-- Devono comparire USAGE più le quattro righe di GRANT qui sopra, e nient'altro:
-- nessun DELETE, nessun riferimento a clienti, ordini_web, tessere o coupons.
SHOW GRANTS FOR 'vendite_app'@'10.10.0.4';


-- =============================================================================
-- CONTROPROVA, se vuoi eseguirla tu con quell'utenza. Il "WHERE 1=0" rende le
-- prove innocue: il controllo dei privilegi avviene comunque, prima di toccare
-- qualsiasi riga. Esiti attesi già verificati da noi su un server di prova.
--
--   UPDATE merci SET esistente = esistente WHERE 1=0;        -- OK
--   UPDATE merci SET codice_EAN = codice_EAN WHERE 1=0;      -- OK
--   UPDATE merci SET prezzo_di_vendita = 1 WHERE 1=0;        -- ERROR 1143 (colonna)
--   UPDATE vendite SET numero = numero WHERE 1=0;            -- OK
--   UPDATE vendite SET importo = 1 WHERE 1=0;                -- ERROR 1143 (colonna)
--   DELETE FROM vendite WHERE 1=0;                           -- ERROR 1142
--   SELECT * FROM clienti LIMIT 1;                           -- ERROR 1142
--
-- Da comunicarci al termine: la password scelta al punto 0).
-- =============================================================================
