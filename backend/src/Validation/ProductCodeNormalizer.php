<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * Normalizzazione e controllo di codice_fornitore / codice_merce presi da un
 * QR.
 *
 * Non c'è una whitelist di caratteri, e non è una svista: l'anagrafica legacy
 * usa una punteggiatura di fatto arbitraria nei codici articolo. Su 75.726
 * articoli, 4.518 hanno un codice con caratteri "interni" fuori da
 * [A-Za-z0-9-] — underscore, punti, barre, spazi, punti e virgola, asterischi
 * — con casi reali come "KIDYNIGHT_DI", "8723.PET", "0081_fba". Il vecchio
 * pattern ^[A-Za-z0-9-]+$ li respingeva tutti con "Parametri non validi",
 * rendendo il 6% del catalogo non vendibile da QR.
 *
 * Il controllo è quindi strutturale, non lessicale:
 * - niente stringhe vuote;
 * - lunghezza entro quella della colonna (varchar(6) e varchar(15));
 * - nessun carattere di controllo, che in un codice non può comparire ed è
 *   sintomo di una scansione corrotta.
 *
 * La sicurezza non dipende da questo filtro: ogni valore finisce solo in
 * prepared statement, mai interpolato in SQL.
 */
final class ProductCodeNormalizer
{
    public const MAX_FORNITORE = 6;  // merci.codice_fornitore varchar(6)
    public const MAX_MERCE = 15;     // merci.codice_merce varchar(15)

    /**
     * @return string|null null se il valore non è utilizzabile come codice
     */
    public function normalize(mixed $value, int $maxLength): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        // Spazi di bordo e spazio unificatore (U+00A0): presenti in una
        // manciata di codici e privi di significato. MariaDB confronta
        // comunque ignorando gli spazi finali, quindi il lookup non cambia.
        $value = trim($value, " \t\n\r\0\x0B\u{00A0}");

        if ($value === '' || mb_strlen($value) > $maxLength) {
            return null;
        }

        if (preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1) {
            return null;
        }

        return $value;
    }
}
