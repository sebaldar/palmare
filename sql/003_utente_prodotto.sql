-- =============================================================================
-- ⚠️  SUPERATO — NON ESEGUIRE. Sostituito da sql/004_utenze_wireguard.sql.
--
-- Questo script crea l'utenza sull'indirizzo pubblico del VPS
-- (203.0.113.10), scelta poi abbandonata: le applicazioni raggiungono il
-- gestionale attraverso la rete privata WireGuard, dove il VPS si presenta
-- come 10.10.0.4. Non è mai stato eseguito. Resta qui perché i commenti sul
-- perché quell'utenza serve e su quali tabelle comprende sono ancora validi,
-- ed è da lì che nasce il 004.
-- =============================================================================

-- =============================================================================
-- Utente MariaDB dedicato a PRODOTTO (prodotto.example.com)
--
-- !! DA FAR ESEGUIRE ALL'AMMINISTRATORE DI db.example.com !!
--
-- L'utenza applicativa "app_generale" non può eseguirlo: ha ALL PRIVILEGES su
-- gestionale ma nessun privilegio globale, quindi né CREATE USER né
-- GRANT OPTION. Vale la stessa procedura seguita per inventario_app.
--
-- ATTENZIONE ALLA PASSWORD: il segnaposto qui sotto è versionato e pubblico.
-- Chi esegue lo script DEVE sostituirlo con una password generata e
-- comunicarla a chi gestisce il .env. Il 29 agosto 2026 lo script gemello
-- (002) è stato eseguito alla lettera, segnaposto compreso, e l'utenza è
-- rimasta con quella password finché non ce ne siamo accorti.
--
-- -----------------------------------------------------------------------------
-- Perché esiste, e perché qui è più urgente che altrove.
--
-- PRODOTTO è l'unica delle tre applicazioni SENZA LOGIN: chiunque, da
-- Internet, può chiamare /api/product. Oggi lo fa con le credenziali di
-- VENDITE, cioè con permesso di scrittura su TUTTO il gestionale — vendite,
-- clienti, ordini_web, tessere, coupons. Le query sono prepared statement e
-- leggono soltanto, quindi non è sfruttabile allo stato attuale del codice;
-- ma il raggio d'azione di qualunque difetto futuro, in un'applicazione
-- pubblica, è l'intero database compresi i dati dei clienti.
--
-- Le nove tabelle qui sotto sono ESATTAMENTE quelle unite dalla JOIN di
-- App\Repository\ProductRepository::baseQuery(), verificate una per una. Non
-- ce n'è una decima: l'applicazione non ha alcun rapporto con clienti e
-- ordini, nonostante il progetto da cui proviene ne mappasse i nomi in configurazione.
-- =============================================================================

CREATE USER IF NOT EXISTS 'prodotto_app'@'203.0.113.10'
    IDENTIFIED BY 'SOSTITUIRE-CON-UNA-PASSWORD-GENERATA';

GRANT SELECT ON `gestionale`.`merci`                   TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`extmerci`                TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`tipoMerce`               TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`classificazioneArticoli` TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`fornitori`               TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`produttori`              TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`materiali`               TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`condizione`              TO 'prodotto_app'@'203.0.113.10';
GRANT SELECT ON `gestionale`.`aliquotaiva`             TO 'prodotto_app'@'203.0.113.10';

FLUSH PRIVILEGES;

-- -----------------------------------------------------------------------------
-- Verifica: SHOW GRANTS deve elencare USAGE più i nove SELECT, e nient'altro.
--
--   SHOW GRANTS FOR 'prodotto_app'@'203.0.113.10';
--
-- Controprova, CON QUELL'UTENTE. Le prime due devono fallire:
--
--   SELECT * FROM vendite LIMIT 1;                    -- atteso: ERROR 1142
--   UPDATE merci SET esistente = esistente WHERE 1=0; -- atteso: ERROR 1142/1143
--   SELECT codice_merce FROM merci LIMIT 1;           -- atteso: OK
-- -----------------------------------------------------------------------------
