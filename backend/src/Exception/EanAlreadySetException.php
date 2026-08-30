<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * L'articolo ha già un codice EAN valido: l'app registra le vendite, non
 * modifica l'anagrafica del gestionale se non per colmare un dato mancante.
 */
final class EanAlreadySetException extends \RuntimeException
{
}
