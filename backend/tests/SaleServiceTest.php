<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\CodeTooLongException;
use App\Exception\EanAlreadyAssignedException;
use App\Exception\EanAlreadySetException;
use App\Service\SaleService;
use PDO;
use PHPUnit\Framework\TestCase;

final class SaleServiceTest extends TestCase
{
    /**
     * SQLite in memoria: serve solo per beginTransaction/commit/rollBack,
     * le scritture reali sono osservate attraverso i doppi dei repository.
     */
    private function connectionFactory(): \Closure
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return static fn (): PDO => $pdo;
    }

    private function service(FakeMerciRepository $merci, FakeVenditaRepository $vendite): SaleService
    {
        return new SaleService($merci, $vendite, $this->connectionFactory());
    }

    public function testVenditaDaEanRegistraEScalaLaGiacenza(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: 5);
        $vendite = new FakeVenditaRepository(numeroRisultante: 3);

        $result = $this->service($merci, $vendite)->registerSale(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]);

        self::assertSame('sale_registered', $result['action']);
        self::assertSame(3, $result['vendita']['numero_oggi']);
        self::assertSame('12,34', $result['vendita']['importo_unitario']);
        self::assertSame(4, $result['vendita']['esistente']);
        self::assertSame(1, $merci->decrementi);
        self::assertSame(1, $vendite->upsert);
    }

    public function testQrSenzaEanValidoNonScriveNulla(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->registerSale(
            ['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '00031', 'quantita' => 1]
        );

        self::assertSame('ean_required', $result['action']);
        self::assertSame(0, $vendite->upsert);
        self::assertSame(0, $merci->decrementi);
    }

    public function testQrConEanMalFormatoChiedeLEan(): void
    {
        // 2.124 articoli reali hanno un codice_EAN presente ma non a 8/13 cifre.
        $merci = FakeMerciRepository::conProdotto(ean: 'ABC-123');

        $result = $this->service($merci, new FakeVenditaRepository())->registerSale(
            ['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '00031', 'quantita' => 1]
        );

        self::assertSame('ean_required', $result['action']);
    }

    public function testUnUpcAInAnagraficaNonVieneTrattatoComeEanMancante(): void
    {
        // 1.420 articoli hanno l'EAN memorizzato a 12 cifre: è un UPC-A
        // valido, non un dato da far "correggere" all'operatore — che così
        // sovrascriverebbe un codice buono.
        $merci = FakeMerciRepository::conProdotto(ean: '871772007579');
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->registerSale(
            ['type' => 'qr', 'fornitore' => 'GEO', 'merce' => '757', 'quantita' => 1]
        );

        self::assertSame('sale_registered', $result['action']);
        self::assertSame(1, $vendite->upsert);
    }

    public function testGiacenzaAZeroRegistraLaVenditaSenzaScalareLInventario(): void
    {
        // 993 articoli reali hanno esistente < 0: il pezzo è sullo scaffale,
        // è l'inventario a essere sbagliato, quindi la vendita passa lo
        // stesso e l'anomalia viene solo segnalata.
        $merci = FakeMerciRepository::conProdotto(esistente: -2);
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->registerSale(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]);

        self::assertSame('sale_registered', $result['action']);
        self::assertTrue($result['vendita']['giacenza_esaurita']);
        self::assertSame(-2, $result['vendita']['esistente'], 'la giacenza non deve scendere ancora');
        self::assertSame(0, $merci->decrementi);
        self::assertSame(1, $vendite->upsert);
    }

    public function testGiacenzaDisponibileNonSegnalaNulla(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: 5);

        $result = $this->service($merci, new FakeVenditaRepository())
            ->registerSale(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]);

        self::assertFalse($result['vendita']['giacenza_esaurita']);
    }

    public function testVenditaDiPiuPezziScalaLaGiacenzaDellaStessaQuantita(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: 5);
        $vendite = new FakeVenditaRepository(numeroRisultante: 3);

        $result = $this->service($merci, $vendite)->registerSale(
            ['type' => 'ean', 'code' => '8001234567890', 'quantita' => 3]
        );

        self::assertSame(3, $result['vendita']['quantita']);
        self::assertSame(2, $result['vendita']['esistente']);
        self::assertFalse($result['vendita']['giacenza_esaurita']);
        self::assertSame(3, $merci->quantitaScalata);
        self::assertSame(3, $vendite->quantitaRegistrata);
        self::assertSame(1, $merci->decrementi, 'un solo UPDATE, non uno per pezzo');
    }

    public function testPiuPezziDiQuantiInGiacenzaFermanoLInventarioAZeroESegnalano(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: 2);
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->registerSale(
            ['type' => 'ean', 'code' => '8001234567890', 'quantita' => 5]
        );

        self::assertSame('sale_registered', $result['action']);
        self::assertSame(5, $vendite->quantitaRegistrata, 'i pezzi venduti si registrano tutti');
        self::assertSame(0, $result['vendita']['esistente'], 'la giacenza si ferma a zero');
        self::assertTrue($result['vendita']['giacenza_esaurita']);
    }

    public function testCorrezioneEanRegistraLaQuantitaScelta(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null, esistente: 10);
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->fixEanAndSell('DJE', '00031', '8009876543210', 4);

        self::assertSame(4, $result['vendita']['quantita']);
        self::assertSame(4, $vendite->quantitaRegistrata);
        self::assertSame(6, $result['vendita']['esistente']);
    }

    public function testGiacenzaNullaNonBloccaENonDecrementa(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: null);
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->registerSale(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]);

        self::assertSame('sale_registered', $result['action']);
        self::assertNull($result['vendita']['esistente']);
        self::assertSame(0, $merci->decrementi);
    }

    public function testCodiceTroppoLungoVieneRifiutatoInveceCheTroncato(): void
    {
        // vendite.codice è varchar(13): 31 articoli reali hanno un
        // codice_merce più lungo.
        $merci = FakeMerciRepository::conProdotto(merce: '1234567890ABCDE');

        $this->expectException(CodeTooLongException::class);
        $this->service($merci, new FakeVenditaRepository())->registerSale(
            ['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]
        );
    }

    public function testCorrezioneEanAggiornaLAnagraficaERegistraLaVendita(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->fixEanAndSell('DJE', '00031', '8009876543210', 1);

        self::assertSame('sale_registered', $result['action']);
        self::assertSame('8009876543210', $merci->eanAggiornato['ean']);
        self::assertSame('8009876543210', $result['product']['codice_ean']);
        self::assertNull($result['ean_precedente'], 'il valore precedente va tracciato per l\'audit');
        self::assertSame(1, $vendite->upsert);
    }

    public function testNonSovrascriveUnEanGiaValido(): void
    {
        // Il vincolo esisteva solo nella UI: una chiamata diretta
        // all'endpoint poteva riscrivere l'EAN di qualunque articolo.
        $merci = FakeMerciRepository::conProdotto(ean: '8001234567890');
        $vendite = new FakeVenditaRepository();

        $this->expectException(EanAlreadySetException::class);

        try {
            $this->service($merci, $vendite)->fixEanAndSell('DJE', '00031', '8009999999999', 1);
        } finally {
            self::assertNull($merci->eanAggiornato, 'l\'anagrafica non deve essere toccata');
            self::assertSame(0, $vendite->upsert);
        }
    }

    public function testRiconfermareLoStessoEanGiaPresenteEConsentito(): void
    {
        // Caso legittimo: retry senza chiave di idempotenza dopo che la
        // prima chiamata era andata a buon fine.
        $merci = FakeMerciRepository::conProdotto(ean: '8001234567890');

        $result = $this->service($merci, new FakeVenditaRepository())
            ->fixEanAndSell('DJE', '00031', '8001234567890', 1);

        self::assertSame('sale_registered', $result['action']);
    }

    public function testEanGiaAssegnatoAdUnAltroArticoloVieneRifiutatoSenzaScrivere(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $merci->eanAssegnatoAdAltri = true;
        $vendite = new FakeVenditaRepository();

        $this->expectException(EanAlreadyAssignedException::class);

        try {
            $this->service($merci, $vendite)->fixEanAndSell('DJE', '00031', '8009876543210', 1);
        } finally {
            self::assertNull($merci->eanAggiornato);
            self::assertSame(0, $vendite->upsert);
            self::assertSame(1, $vendite->lockRilasciati, 'il lock va rilasciato anche in errore');
        }
    }

    public function testGiacenzaAzzerataDaUnaVenditaConcorrenteVieneSegnalata(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: 1);
        $merci->giacenzaDecrementabile = false; // un altro operatore ha preso l'ultimo pezzo
        $vendite = new FakeVenditaRepository();

        $result = $this->service($merci, $vendite)->registerSale(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]);

        self::assertSame('sale_registered', $result['action']);
        self::assertTrue($result['vendita']['giacenza_esaurita']);
        self::assertNull(
            $result['vendita']['esistente'],
            'il valore letto prima della race non va riportato come attuale'
        );
        self::assertSame(1, $vendite->upsert);
        self::assertSame(1, $vendite->lockRilasciati);
    }

    public function testIlLockGiornalieroVieneSempreRilasciato(): void
    {
        $merci = FakeMerciRepository::conProdotto();
        $vendite = new FakeVenditaRepository();

        $this->service($merci, $vendite)->registerSale(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 1]);

        self::assertSame(1, $vendite->lockAcquisiti);
        self::assertSame(1, $vendite->lockRilasciati);
    }
}
