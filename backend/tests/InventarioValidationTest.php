<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\ValidationException;
use App\Http\Request;
use App\Validation\NomeFileValidator;
use App\Validation\QuantitaNormalizer;
use App\Validation\ScanRequestValidator;
use PHPUnit\Framework\TestCase;

/**
 * Il confine di ingresso specifico di INVENTARIO: il nome del file (che
 * finisce in un percorso sul filesystem, con l'endpoint di download
 * raggiungibile da Internet) e le quantità negative, ammesse qui e solo qui.
 */
final class InventarioValidationTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        $reflection = new \ReflectionClass(Request::class);
        $request = $reflection->newInstanceWithoutConstructor();
        foreach (['method' => 'POST', 'path' => '/api/inventario/scan', 'body' => $body, 'clientIp' => '203.0.113.7'] as $name => $value) {
            $reflection->getProperty($name)->setValue($request, $value);
        }

        return $request;
    }

    private function scanner(): ScanRequestValidator
    {
        return new ScanRequestValidator(quantita: new QuantitaNormalizer(consentiNegativi: true));
    }

    public function testLaQuantitaNegativaEAmmessaSoloInInventario(): void
    {
        $body = ['type' => 'ean', 'code' => '8001234567890', 'quantita' => -2];

        $input = $this->scanner()->validate($this->request($body));
        self::assertSame(-2, $input['quantita']);

        // Lo stesso corpo, sul validatore di VENDITE, resta rifiutato.
        $this->expectException(ValidationException::class);
        (new ScanRequestValidator())->validate($this->request($body));
    }

    public function testLaQuantitaNegativaAccettaAncheLaFormaStringa(): void
    {
        $input = $this->scanner()->validate(
            $this->request(['type' => 'ean', 'code' => '8001234567890', 'quantita' => '-1'])
        );

        self::assertSame(-1, $input['quantita']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function quantitaNonValide(): iterable
    {
        yield 'zero' => [0];
        yield 'oltre il tetto in negativo' => [-100];
        yield 'oltre il tetto in positivo' => [100];
        yield 'decimale' => [-2.5];
        yield 'solo il segno' => ['-'];
        yield 'testo' => ['meno uno'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('quantitaNonValide')]
    public function testQuantitaNonValideRifiutateAncheConINegativiAmmessi(mixed $quantita): void
    {
        $this->expectException(ValidationException::class);
        $this->scanner()->validate($this->request(['type' => 'ean', 'code' => '8001234567890', 'quantita' => $quantita]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nomiValidi(): iterable
    {
        yield 'con data' => ['inventario-2026-08-29'];
        yield 'con underscore' => ['magazzino_retro'];
        yield 'solo cifre' => ['20260829'];
        yield 'lunghezza massima' => [str_repeat('a', 60)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nomiValidi')]
    public function testNomiValidi(string $nome): void
    {
        self::assertSame($nome, (new NomeFileValidator())->validate($nome));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function nomiRifiutati(): iterable
    {
        yield 'risalita' => ['../../etc/passwd'];
        yield 'due punti' => ['..'];
        yield 'estensione esplicita' => ['conta.txt'];
        yield 'barra' => ['sotto/conta'];
        yield 'barra rovescia' => ['sotto\\conta'];
        yield 'byte nullo' => ["conta\0"];
        yield 'a capo' => ["conta\nDisposition: x"];
        yield 'virgolette' => ['conta"; rm -rf'];
        yield 'spazio interno' => ['inventario magazzino'];
        yield 'inizia con trattino' => ['-conta'];
        yield 'troppo lungo' => [str_repeat('a', 61)];
        yield 'vuoto' => [''];
        yield 'non stringa' => [42];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nomiRifiutati')]
    public function testNomiRifiutati(mixed $nome): void
    {
        $this->expectException(ValidationException::class);
        (new NomeFileValidator())->validate($nome);
    }
}
