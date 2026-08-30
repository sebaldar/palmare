-- Migrazione additiva e non distruttiva sullo schema legacy condiviso
-- (gestionale). Nessuna perdita/modifica di dati: aggiunge solo due
-- indici mancanti, verificati assenti con SHOW INDEX prima di questa
-- migrazione.
--
-- Perché serve:
-- - "vendite" non ha alcuna chiave primaria né indice: il lookup
--   (canale_fiscale, data, fornitore, codice) usato ad ogni vendita
--   registrata da VENDITE (backend/src/Repository/VenditaRepository.php)
--   sarebbe altrimenti una full-scan della tabella (~300k righe e in
--   crescita). L'app applica comunque un lock applicativo (GET_LOCK) per la
--   concorrenza, indipendentemente da questo indice.
-- - "merci.codice_EAN" non è indicizzato: usato per la scansione EAN diretta
--   (VenditaRepository/MerciRepository::findByEan) e per la verifica di
--   unicità nel flusso "Inserisci EAN" (isEanAssignedToOther).
--
-- Eseguita una tantum, verificata contro db.example.com/gestionale
-- (entrambe le tabelle InnoDB: ADD INDEX è online, non blocca le scritture
-- concorrenti su MariaDB con ALGORITHM=INPLACE, default).

ALTER TABLE vendite
    ADD INDEX idx_vendite_lookup (canale_fiscale, data, fornitore, codice);

ALTER TABLE merci
    ADD INDEX idx_merci_codice_ean (codice_EAN);
