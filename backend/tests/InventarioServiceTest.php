<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\EanAlreadyAssignedException;
use App\Exception\EanAlreadySetException;
use App\Exception\InventarioWriteException;
use App\Service\InventarioService;
use PDO;
use PHPUnit\Framework\TestCase;

final class InventarioServiceTest extends TestCase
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

    private function service(FakeMerciRepository $merci, FakeInventarioFileRepository $file): InventarioService
    {
        return new InventarioService($merci, $file, $this->connectionFactory());
    }

    public function testConteggioDaEanScriveUnaRigaNelFile(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: '8001234567890', esistente: 5);
        $file = new FakeInventarioFileRepository();

        $result = $this->service($merci, $file)->conta(
            ['type' => 'ean', 'code' => '8001234567890', 'quantita' => 3],
            'inventario-magazzino'
        );

        self::assertSame('count_registered', $result['action']);
        self::assertSame(
            [['file' => 'inventario-magazzino', 'ean' => '8001234567890', 'numero' => 3]],
            $file->righe
        );
        self::assertSame(3, $result['conteggio']['totale_articolo']);
    }

    /**
     * Il vincolo centrale dell'applicazione: l'inventario conta, non vende.
     * La giacenza del gestionale viene letta e mostrata, mai modificata.
     */
    public function testIlConteggioNonToccaMaiLaGiacenzaDelGestionale(): void
    {
        $merci = FakeMerciRepository::conProdotto(esistente: 5);
        $file = new FakeInventarioFileRepository();

        $result = $this->service($merci, $file)->conta(
            ['type' => 'ean', 'code' => '8001234567890', 'quantita' => 4],
            'conta'
        );

        self::assertSame(0, $merci->decrementi);
        self::assertSame(5, $result['product']['esistente'], 'la giacenza resta quella letta in anagrafica');
    }

    public function testCorrezioneConQuantitaNegativa(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: '8001234567890');
        $file = new FakeInventarioFileRepository();
        $service = $this->service($merci, $file);

        $service->conta(['type' => 'ean', 'code' => '8001234567890', 'quantita' => 2], 'conta');
        $result = $service->conta(['type' => 'ean', 'code' => '8001234567890', 'quantita' => -1], 'conta');

        self::assertCount(2, $file->righe);
        self::assertSame(-1, $file->righe[1]['numero']);
        self::assertSame(1, $result['conteggio']['totale_articolo']);
    }

    public function testQrSenzaEanValidoNonScriveNulla(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $file = new FakeInventarioFileRepository();

        $result = $this->service($merci, $file)->conta(
            ['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '00031', 'quantita' => 1],
            'conta'
        );

        self::assertSame('ean_required', $result['action']);
        self::assertSame([], $file->righe, 'senza EAN la riga non avrebbe la chiave che il gestionale rilegge');
        self::assertNull($merci->eanAggiornato);
    }

    /**
     * 1.420 articoli conservano in anagrafica un UPC-A a 12 cifre. Nel file
     * deve finire quella forma, non la sua normalizzazione a 13: il
     * gestionale conosce il codice che ha memorizzato lui.
     */
    public function testNelFileFinisceLEanDellAnagraficaNonQuelloNormalizzato(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: '087123456789');
        $file = new FakeInventarioFileRepository();

        $this->service($merci, $file)->conta(
            ['type' => 'ean', 'code' => '0087123456789', 'quantita' => 1],
            'conta'
        );

        self::assertSame('087123456789', $file->righe[0]['ean']);
    }

    public function testCorrezioneEanAssegnaEPoiConta(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $file = new FakeInventarioFileRepository();

        $result = $this->service($merci, $file)->fixEanAndCount('DJE', '00031', '8001234567890', 2, 'conta');

        self::assertSame(
            ['fornitore' => 'DJE', 'merce' => '00031', 'ean' => '8001234567890'],
            $merci->eanAggiornato
        );
        self::assertSame('count_registered', $result['action']);
        self::assertSame('8001234567890', $file->righe[0]['ean']);
        self::assertSame(2, $file->righe[0]['numero']);
        self::assertNull($result['ean_precedente'], 'tracciato per l\'audit: prima non c\'era nulla');
    }

    public function testUnEanGiaValorizzatoNonVieneSovrascritto(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: '8001234567890');
        $file = new FakeInventarioFileRepository();

        $this->expectException(EanAlreadySetException::class);

        try {
            $this->service($merci, $file)->fixEanAndCount('DJE', '00031', '4006381333931', 1, 'conta');
        } finally {
            self::assertNull($merci->eanAggiornato);
            self::assertSame([], $file->righe);
        }
    }

    public function testUnEanGiaAssegnatoAdUnAltroArticoloNonVieneDuplicato(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $merci->eanAssegnatoAdAltri = true;
        $file = new FakeInventarioFileRepository();

        $this->expectException(EanAlreadyAssignedException::class);

        try {
            $this->service($merci, $file)->fixEanAndCount('DJE', '00031', '8001234567890', 1, 'conta');
        } finally {
            self::assertNull($merci->eanAggiornato);
            self::assertSame([], $file->righe, 'niente riga: la transazione è stata annullata');
        }
    }

    /**
     * Documenta l'ordine scelto: prima il commit dell'EAN in anagrafica, poi
     * la riga sul file. Se il file fallisce, l'EAN resta assegnato e la
     * riscansione successiva passa liscia — mentre nell'ordine inverso
     * resterebbe un pezzo contato sotto un EAN che l'anagrafica non conosce.
     */
    public function testSeIlFileFallisceLEanRestaComunqueAssegnato(): void
    {
        $merci = FakeMerciRepository::conProdotto(ean: null);
        $file = new FakeInventarioFileRepository();
        $file->scritturaFallisce = true;

        $this->expectException(InventarioWriteException::class);

        try {
            $this->service($merci, $file)->fixEanAndCount('DJE', '00031', '8001234567890', 1, 'conta');
        } finally {
            self::assertNotNull($merci->eanAggiornato);
        }
    }
}
