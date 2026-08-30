<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Una richiesta con la stessa chiave di idempotenza è già in corso (o si è
 * interrotta dopo aver scritto sul DB legacy): ripeterla rischierebbe di
 * duplicare la vendita.
 */
final class RequestInProgressException extends \RuntimeException
{
}
