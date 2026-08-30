<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\ValidationException;
use App\Http\Request;
use App\Validation\EanRequestValidator;
use App\Validation\IdempotencyKeyValidator;
use App\Validation\LoginRequestValidator;
use App\Validation\ScanRequestValidator;
use PHPUnit\Framework\TestCase;

/**
 * I validatori sono il confine di ingresso dell'API, raggiungibile da
 * Internet: qui si verifica che quel confine tenga.
 */
final class ValidationTest extends TestCase
{
    /**
     * @param array<string, mixed> $body
     */
    private function request(array $body): Request
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/vendita';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';

        // Request::fromGlobals legge php://input, non sostituibile in test:
        // si ricostruisce l'oggetto per riflessione a partire dal corpo.
        $reflection = new \ReflectionClass(Request::class);
        $request = $reflection->newInstanceWithoutConstructor();
        foreach (['method' => 'POST', 'path' => '/api/vendita', 'body' => $body, 'clientIp' => '203.0.113.7'] as $name => $value) {
            $property = $reflection->getProperty($name);
            $property->setValue($request, $value);
        }

        return $request;
    }

    public function testEanValidoAOttoETrediciCifre(): void
    {
        $validator = new ScanRequestValidator();

        self::assertSame(
            ['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1],
            $validator->validate($this->request(['type' => 'ean', 'code' => '8001234567890']))
        );
        self::assertSame(
            ['type' => 'ean', 'code' => '80012345', 'quantita' => 1],
            $validator->validate($this->request(['type' => 'ean', 'code' => '80012345']))
        );
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function scansioniNonValide(): iterable
    {
        yield 'tipo sconosciuto' => [['type' => 'nfc', 'code' => '8001234567890']];
        yield 'tipo assente' => [['code' => '8001234567890']];
        yield 'EAN a 11 cifre' => [['type' => 'ean', 'code' => '80012345678']];
        yield 'EAN a 14 cifre' => [['type' => 'ean', 'code' => '80012345678901']];
        yield 'EAN non numerico' => [['type' => 'ean', 'code' => '800123456789X']];
        yield 'EAN numerico ma non stringa' => [['type' => 'ean', 'code' => 8001234567890]];
        yield 'fornitore mancante' => [['type' => 'qr', 'merce' => '00031']];
        yield 'fornitore oltre varchar(6)' => [['type' => 'qr', 'fornitore' => 'FORNITORE', 'merce' => '00031']];
        yield 'fornitore non stringa' => [['type' => 'qr', 'fornitore' => 42, 'merce' => '00031']];
        yield 'merce vuota' => [['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '']];
        yield 'quantità zero' => [['type' => 'ean', 'code' => '8001234567890', 'quantita' => 0]];
        yield 'quantità negativa' => [['type' => 'ean', 'code' => '8001234567890', 'quantita' => -3]];
        yield 'quantità oltre il tetto' => [['type' => 'ean', 'code' => '8001234567890', 'quantita' => 100]];
        yield 'quantità decimale' => [['type' => 'ean', 'code' => '8001234567890', 'quantita' => 2.5]];
        yield 'quantità non numerica' => [['type' => 'ean', 'code' => '8001234567890', 'quantita' => 'tre']];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('scansioniNonValide')]
    public function testScansioniNonValideVengonoRifiutate(array $body): void
    {
        $this->expectException(ValidationException::class);
        (new ScanRequestValidator())->validate($this->request($body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function codiciMerceReali(): iterable
    {
        // Tutti presi dall'anagrafica di produzione. Il vecchio pattern
        // ^[A-Za-z0-9-]+$ respingeva tutti quelli non alfanumerici,
        // rendendo 4.518 articoli non vendibili da QR con "Parametri non
        // validi" — il difetto segnalato dal negozio il 2026-08-06.
        yield 'trattini' => ['18-6203-01'];
        yield 'lettere e trattino' => ['VWS5-EX5N'];
        yield 'solo cifre' => ['7600000846'];
        yield 'underscore' => ['KIDYNIGHT_DI'];
        yield 'punto' => ['8723.PET'];
        yield 'underscore e lettere' => ['0081_fba'];
        yield 'punto e sigla' => ['FDE1829.DUN'];
        yield 'trattino, punto, lettere' => ['KIDYALARM-GR.KW'];
        yield 'lunghezza massima consentita' => ['123456789012345'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('codiciMerceReali')]
    public function testCodiciMerceRealiSonoAccettati(string $merce): void
    {
        self::assertSame(
            ['type' => 'qr', 'fornitore' => 'BOR', 'merce' => $merce, 'quantita' => 1],
            (new ScanRequestValidator())->validate(
                $this->request(['type' => 'qr', 'fornitore' => 'BOR', 'merce' => $merce])
            )
        );
    }

    public function testGliSpaziDiBordoVengonoRimossi(): void
    {
        // Una manciata di codici legacy ha spazi di riempimento; MariaDB
        // confronta comunque ignorando quelli finali.
        self::assertSame(
            ['type' => 'qr', 'fornitore' => 'BOR', 'merce' => 'DECO_57', 'quantita' => 1],
            (new ScanRequestValidator())->validate(
                $this->request(['type' => 'qr', 'fornitore' => ' BOR ', 'merce' => "DECO_57\u{00A0}"])
            )
        );
    }

    public function testCodiceOltreLaLunghezzaDellaColonnaVieneRifiutato(): void
    {
        // merci.codice_merce è varchar(15).
        $this->expectException(ValidationException::class);
        (new ScanRequestValidator())->validate(
            $this->request(['type' => 'qr', 'fornitore' => 'BOR', 'merce' => str_repeat('X', 16)])
        );
    }

    public function testCaratteriDiControlloVengonoRifiutati(): void
    {
        // Non compaiono in nessun codice reale: sono sintomo di una
        // scansione corrotta.
        $this->expectException(ValidationException::class);
        (new ScanRequestValidator())->validate(
            $this->request(['type' => 'qr', 'fornitore' => 'BOR', 'merce' => "DECO\x0057"])
        );
    }

    public function testUpcAADodiciCifreDiventaEan13(): void
    {
        // 0871772007579 in anagrafica = UPC-A 871772007579 stampato sulla
        // confezione: il lettore restituisce 12 cifre, l'app le scartava.
        // Sono 5.109 articoli con EAN-13 che inizia per zero, più 1.420
        // memorizzati direttamente a 12 cifre.
        $scansione = (new ScanRequestValidator())->validate(
            $this->request(['type' => 'ean', 'code' => '871772007579'])
        );

        self::assertSame('0871772007579', $scansione['code']);
    }

    public function testCorrezioneEanNormalizzaLUpcAPrimaDiScrivereInAnagrafica(): void
    {
        $correzione = (new EanRequestValidator())->validate($this->request([
            'fornitore' => 'DJE',
            'merce' => '00031',
            'ean' => '871772007579',
        ]));

        self::assertSame('0871772007579', $correzione['ean']);
    }

    public function testQuantitaAssenteValeUnPezzo(): void
    {
        // Un dispositivo con il JavaScript vecchio in cache non invia il
        // campo: deve continuare a registrare un pezzo per scansione.
        $scansione = (new ScanRequestValidator())->validate(
            $this->request(['type' => 'ean', 'code' => '8001234567890'])
        );

        self::assertSame(1, $scansione['quantita']);
    }

    public function testQuantitaValidaVieneAccettataAncheComeStringa(): void
    {
        // L'input number del browser può arrivare come stringa a seconda di
        // come il client serializza il valore.
        $scansione = (new ScanRequestValidator())->validate(
            $this->request(['type' => 'ean', 'code' => '8001234567890', 'quantita' => '7'])
        );

        self::assertSame(7, $scansione['quantita']);
    }

    public function testCorrezioneEanAccettaLaQuantita(): void
    {
        $correzione = (new EanRequestValidator())->validate($this->request([
            'fornitore' => 'DJE',
            'merce' => '00031',
            'ean' => '8001234567890',
            'quantita' => 3,
        ]));

        self::assertSame(3, $correzione['quantita']);
    }

    public function testCorrezioneEanRifiutaUnaQuantitaNonValida(): void
    {
        $this->expectException(ValidationException::class);
        (new EanRequestValidator())->validate($this->request([
            'fornitore' => 'DJE',
            'merce' => '00031',
            'ean' => '8001234567890',
            'quantita' => 0,
        ]));
    }

    public function testCorrezioneEanRichiedeUnEanBenFormato(): void
    {
        $this->expectException(ValidationException::class);
        (new EanRequestValidator())->validate(
            $this->request(['fornitore' => 'DJE', 'merce' => '00031', 'ean' => '123'])
        );
    }

    public function testLoginRichiedeUnEmailValidaEUnaPasswordNonVuota(): void
    {
        $validator = new LoginRequestValidator();

        self::assertSame(
            ['email' => 'operatore@example.com', 'password' => 'segreta'],
            $validator->validate($this->request(['email' => 'operatore@example.com', 'password' => 'segreta']))
        );

        $this->expectException(ValidationException::class);
        $validator->validate($this->request(['email' => 'operatore@example.com', 'password' => '']));
    }

    public function testChiaveDiIdempotenzaOpzionaleMaSeCEDeveEssereBenFormata(): void
    {
        $validator = new IdempotencyKeyValidator();

        self::assertNull($validator->validate($this->request(['type' => 'ean', 'code' => '8001234567890'])));
        self::assertSame(
            'a1b2c3d4e5f60718',
            $validator->validate($this->request(['idempotency_key' => 'a1b2c3d4e5f60718']))
        );

        $this->expectException(ValidationException::class);
        $validator->validate($this->request(['idempotency_key' => 'troppo/corta!']));
    }
}
