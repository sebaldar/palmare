<?php

declare(strict_types=1);

namespace App\Tests;

use App\Http\Response;

/**
 * Response tiene stato e payload privati e li scrive solo in send(), che
 * richiede header non ancora inviati: per verificarne il contenuto in un test
 * si legge direttamente, invece di catturare l'output.
 */
final class ResponseInspector
{
    public static function stato(Response $response): int
    {
        return (new \ReflectionProperty(Response::class, 'status'))->getValue($response);
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(Response $response): array
    {
        return (new \ReflectionProperty(Response::class, 'payload'))->getValue($response);
    }
}
