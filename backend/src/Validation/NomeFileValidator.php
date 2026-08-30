<?php

declare(strict_types=1);

namespace App\Validation;

use App\Exception\ValidationException;

/**
 * Nome di un file di inventario, così come arriva dal client.
 *
 * Il nome finisce in un percorso sul filesystem e l'endpoint di download è
 * raggiungibile da Internet: è il punto in cui un "../../etc/passwd" o un
 * "%2e%2e%2f" proverebbe a uscire dalla directory dei dati. La whitelist è
 * quindi volutamente stretta e **non ammette il punto**: senza il punto la
 * sequenza ".." non è nemmeno esprimibile, e non serve fidarsi di una
 * normalizzazione fatta bene.
 *
 * L'estensione non fa parte del nome: la aggiunge il repository (.txt), così
 * il client non può sceglierla e non esiste modo di creare un file con
 * un'estensione diversa da quella prevista.
 */
final class NomeFileValidator
{
    public const MAX_LENGTH = 60;

    /**
     * Il modificatore D non è decorativo: senza, "$" in PCRE accetta un
     * a-capo finale, e un nome come "conta\n" passerebbe la validazione per
     * poi finire dentro l'header Content-Disposition del download — cioè una
     * response splitting servita su un piatto.
     */
    private const PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]{0,59}$/D';

    /**
     * @throws ValidationException
     */
    public function validate(mixed $value): string
    {
        if (!is_string($value)) {
            throw new ValidationException('Nome del file mancante.');
        }

        // Solo spazi e tabulazioni: il charlist predefinito di trim()
        // comprende anche "\0", e un "conta\0" verrebbe silenziosamente
        // trasformato nel nome di un altro file invece di essere rifiutato.
        $nome = trim($value, " \t");

        if ($nome === '') {
            throw new ValidationException('Il nome del file non può essere vuoto.');
        }

        if (preg_match(self::PATTERN, $nome) !== 1) {
            throw new ValidationException(
                'Nome del file non valido: usa solo lettere, numeri, trattino e underscore (massimo '
                . self::MAX_LENGTH . ' caratteri).'
            );
        }

        return $nome;
    }

    /** Per i controlli di sicurezza fatti a valle, dove non c'è un input da messaggiare. */
    public function isValido(string $nome): bool
    {
        return preg_match(self::PATTERN, $nome) === 1;
    }
}
