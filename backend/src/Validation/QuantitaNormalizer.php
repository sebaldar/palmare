<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * Quantità di pezzi trattati in una sola scansione.
 *
 * Il campo è opzionale: un dispositivo con il JavaScript vecchio in cache non
 * lo invia e continua a registrare un pezzo per scansione, come prima.
 *
 * Il tetto non è un limite del gestionale ma una protezione contro l'errore di
 * battitura alla cassa: "12" al posto di "1" si corregge, "1200" scriverebbe
 * un numero fuori scala nel registro vendite e scalerebbe l'inventario di
 * conseguenza, senza che l'app possa annullarlo.
 *
 * I valori negativi sono ammessi solo dove hanno un significato, cioè in
 * INVENTARIO ($consentiNegativi): il file di inventario è una sequenza di
 * scansioni in sola aggiunta, e una riga con numero negativo è il modo in cui
 * si corregge un pezzo contato di troppo senza cancellare la traccia di ciò
 * che è successo. In VENDITE una quantità negativa non ha alcun significato
 * — un reso non è una vendita da annullare a colpi di segno meno sul registro
 * — e resta rifiutata.
 */
final class QuantitaNormalizer
{
    public const DEFAULT = 1;
    public const MAX = 99;

    public function __construct(private readonly bool $consentiNegativi = false)
    {
    }

    /**
     * @return int|null null se il valore non è utilizzabile come quantità
     */
    public function normalize(mixed $value): ?int
    {
        if ($value === null) {
            return self::DEFAULT;
        }

        if (is_int($value)) {
            $quantita = $value;
        } elseif (is_string($value) && $this->isIntero(trim($value))) {
            $quantita = (int) trim($value);
        } else {
            // Compresi i float: "2.5 pezzi" non ha significato qui, e
            // arrotondare silenziosamente falserebbe il registro.
            return null;
        }

        // Zero non è né un conteggio né una correzione: scriverebbe una riga
        // che non dice nulla.
        if ($quantita === 0) {
            return null;
        }

        if (!$this->consentiNegativi && $quantita < 0) {
            return null;
        }

        if (abs($quantita) > self::MAX) {
            return null;
        }

        return $quantita;
    }

    private function isIntero(string $value): bool
    {
        if ($this->consentiNegativi && str_starts_with($value, '-')) {
            return ctype_digit(substr($value, 1));
        }

        return ctype_digit($value);
    }
}
