<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Scansione ricevuta senza un file di inventario attivo in sessione: succede
 * quando la sessione scade o riparte mentre l'app è aperta sullo scanner.
 */
final class NoInventarioFileException extends \RuntimeException
{
}
