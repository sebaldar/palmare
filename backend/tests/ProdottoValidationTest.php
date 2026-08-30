<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\ValidationException;
use App\Validation\ProductRequestValidator;
use PHPUnit\Framework\TestCase;

/**
 * Il confine di ingresso di PRODOTTO. Separato da ValidationTest, che copre i
 * validatori di VENDITE e INVENTARIO: qui il confine conta più che altrove,
 * perché l'endpoint è pubblico e senza login, quindi raggiungibile da
 * chiunque e non solo dai dipendenti con l'app in mano.
 */
final class ProdottoValidationTest extends TestCase
{
    public function testEanValidoAOttoETrediciCifre(): void
    {
        $validator = new ProductRequestValidator();

        foreach (['12345670', '8001234567890'] as $code) {
            $input = $validator->validate(TestRequest::conCorpo(['type' => 'ean', 'code' => $code]));
            self::assertSame(['type' => 'ean', 'code' => $code], $input);
        }
    }

    /**
     * I lettori restituiscono un UPC-A in 12 cifre, l'anagrafica lo memorizza
     * quasi sempre normalizzato a 13: senza questa conversione la scansione
     * verrebbe scartata prima ancora di interrogare il gestionale.
     */
    public function testUpcAADodiciCifreDiventaEan13(): void
    {
        $input = (new ProductRequestValidator())->validate(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '087123456789'])
        );

        self::assertSame('0087123456789', $input['code']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codiciMerceReali(): iterable
    {
        // Tutti presi dall'anagrafica di produzione. Un pattern
        // ^[A-Za-z0-9-]+$ li respingerebbe, rendendo 4.518 articoli non
        // consultabili da QR: è il difetto corretto il 2026-08-06, da non
        // reintrodurre.
        yield 'trattini' => ['18-6203-01'];
        yield 'underscore' => ['KIDYNIGHT_DI'];
        yield 'punto' => ['8723.PET'];
        yield 'minuscole e underscore' => ['0081_fba'];
        yield 'solo cifre' => ['7600000846'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codiciMerceReali')]
    public function testCodiciMerceRealiSonoAccettati(string $merce): void
    {
        $input = (new ProductRequestValidator())->validate(
            TestRequest::conCorpo(['type' => 'qr', 'fornitore' => 'DJE', 'merce' => $merce])
        );

        self::assertSame($merce, $input['merce']);
    }

    public function testGliSpaziDiBordoVengonoRimossi(): void
    {
        $input = (new ProductRequestValidator())->validate(
            TestRequest::conCorpo(['type' => 'qr', 'fornitore' => " DJE\u{00A0}", 'merce' => ' 00031 '])
        );

        self::assertSame('DJE', $input['fornitore']);
        self::assertSame('00031', $input['merce']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function richiesteNonValide(): iterable
    {
        yield 'tipo assente' => [[]];
        yield 'tipo sconosciuto' => [['type' => 'xyz', 'code' => '8001234567890']];
        yield 'ean troppo corto' => [['type' => 'ean', 'code' => '1234567']];
        yield 'ean con lettere' => [['type' => 'ean', 'code' => '800123456789A']];
        yield 'ean non stringa' => [['type' => 'ean', 'code' => 8001234567890]];
        yield 'fornitore vuoto' => [['type' => 'qr', 'fornitore' => '', 'merce' => '00031']];
        yield 'merce vuota' => [['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '']];
        yield 'fornitore oltre la colonna' => [['type' => 'qr', 'fornitore' => 'ABCDEFG', 'merce' => '00031']];
        yield 'merce oltre la colonna' => [['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '0123456789012345']];
        yield 'carattere di controllo' => [['type' => 'qr', 'fornitore' => "DJ\u{0001}", 'merce' => '00031']];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('richiesteNonValide')]
    public function testRichiesteNonValideVengonoRifiutate(array $body): void
    {
        $this->expectException(ValidationException::class);
        (new ProductRequestValidator())->validate(TestRequest::conCorpo($body));
    }
}
