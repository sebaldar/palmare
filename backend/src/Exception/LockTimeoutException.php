<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * GET_LOCK() su MariaDB non acquisito entro il timeout: un'altra richiesta
 * sta già scrivendo sulla stessa combinazione fornitore/codice/giorno.
 */
final class LockTimeoutException extends \RuntimeException
{
}
