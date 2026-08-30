<?php

declare(strict_types=1);

namespace App\Tests;

use App\Http\Request;

/**
 * Request::fromGlobals legge php://input, che in un test non è sostituibile:
 * l'oggetto viene ricostruito per riflessione a partire dal corpo.
 */
final class TestRequest
{
    /**
     * @param array<string, mixed> $body
     */
    public static function conCorpo(array $body): Request
    {
        $reflection = new \ReflectionClass(Request::class);
        $request = $reflection->newInstanceWithoutConstructor();

        foreach (['method' => 'POST', 'path' => '/api/product', 'body' => $body] as $nome => $valore) {
            $reflection->getProperty($nome)->setValue($request, $valore);
        }

        return $request;
    }
}
