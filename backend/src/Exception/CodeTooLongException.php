<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * merci.codice_merce supera i 13 caratteri di vendite.codice: registrare la
 * vendita troncando il codice corromperebbe la chiave di accoppiamento per
 * le vendite future dello stesso articolo, quindi si rifiuta l'operazione
 * invece di troncare silenziosamente.
 */
final class CodeTooLongException extends \RuntimeException
{
}
