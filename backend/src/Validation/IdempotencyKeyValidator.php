<?php

declare(strict_types=1);

namespace App\Validation;

use App\Exception\ValidationException;
use App\Http\Request;

/**
 * Chiave di idempotenza della richiesta (una per scansione, generata dal
 * client con crypto.randomUUID()).
 *
 * È volutamente **opzionale**: gli asset della PWA sono stati serviti per
 * mesi con "Cache-Control: immutable, max-age=30d" su URL non versionati, e
 * un dispositivo con il JavaScript vecchio in cache non la invierebbe.
 * Renderla obbligatoria subito bloccherebbe le vendite in negozio finché la
 * cache non scade. Quando tutti i dispositivi avranno la versione nuova
 * (verificabile dal log applicativo: "Vendita senza chiave di idempotenza"),
 * si potrà rendere obbligatoria eliminando il ramo null.
 */
final class IdempotencyKeyValidator
{
    private const PATTERN = '/^[A-Za-z0-9_-]{8,64}$/';

    public function validate(Request $request): ?string
    {
        $key = $request->input('idempotency_key');

        if ($key === null) {
            return null;
        }

        if (!is_string($key) || preg_match(self::PATTERN, $key) !== 1) {
            throw new ValidationException('Chiave di idempotenza non valida.');
        }

        return $key;
    }
}
