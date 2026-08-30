<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\InventarioFileExistsException;
use App\Exception\InventarioFileNotFoundException;
use App\Repository\InventarioFileRepository;
use PHPUnit\Framework\TestCase;

/**
 * Il file di inventario è il prodotto finale del lavoro e verrà rimandato al
 * gestionale: il formato di ciò che viene scritto è un contratto, non un
 * dettaglio, e viene verificato byte per byte.
 */
final class InventarioFileRepositoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/inventario-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
    }

    private function repository(): InventarioFileRepository
    {
        return new InventarioFileRepository($this->directory);
    }

    private function contenutoGrezzo(string $nome): string
    {
        return (string) file_get_contents($this->directory . '/' . $nome . '.txt');
    }

    public function testRigaScrittaConTabECrlf(): void
    {
        $repository = $this->repository();
        $repository->crea('inventario-magazzino');

        $repository->aggiungi('inventario-magazzino', '8001234567890', 3);

        self::assertSame("8001234567890\t3\r\n", $this->contenutoGrezzo('inventario-magazzino'));
    }

    public function testUnaRigaPerScansioneAnchePerLoStessoArticolo(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');

        $repository->aggiungi('conta', '8001234567890', 2);
        $esito = $repository->aggiungi('conta', '8001234567890', 1);

        self::assertSame(
            "8001234567890\t2\r\n8001234567890\t1\r\n",
            $this->contenutoGrezzo('conta')
        );
        self::assertSame(2, $esito['righe']);
        self::assertSame(3, $esito['pezzi']);
        self::assertSame(3, $esito['totale_articolo']);
    }

    public function testLaCorrezioneEUnaRigaNegativaCheNonCancellaLePrecedenti(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');

        $repository->aggiungi('conta', '8001234567890', 2);
        $esito = $repository->aggiungi('conta', '8001234567890', -1);

        self::assertSame("8001234567890\t2\r\n8001234567890\t-1\r\n", $this->contenutoGrezzo('conta'));
        self::assertSame(2, $esito['righe'], 'la correzione è una riga in più, non una riga in meno');
        self::assertSame(1, $esito['totale_articolo']);
    }

    public function testTotaliPerArticoloDistintiFraEanDiversi(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');

        $repository->aggiungi('conta', '8001234567890', 5);
        $esito = $repository->aggiungi('conta', '4006381333931', 2);

        self::assertSame(2, $esito['totale_articolo'], 'il totale è quello dell\'articolo appena scansionato');
        self::assertSame(7, $esito['pezzi']);
    }

    public function testUnFileSenzaFineRigaFinaleNonFondeLeDueRighe(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');
        // Come lo lascerebbe una scrittura interrotta a metà, o un editor che
        // non chiude l'ultima riga.
        file_put_contents($this->directory . '/conta.txt', "8001234567890\t2");

        $repository->aggiungi('conta', '4006381333931', 1);

        self::assertSame(
            "8001234567890\t2\r\n4006381333931\t1\r\n",
            $this->contenutoGrezzo('conta')
        );
    }

    public function testInLetturaSiTolleranoSpaziAlPostoDelTabELfAlPostoDiCrlf(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');
        // Un file ripassato da un editor: TAB diventati spazi, CRLF diventati LF.
        file_put_contents($this->directory . '/conta.txt', "8001234567890   2\n4006381333931 1\n");

        self::assertSame(['righe' => 2, 'pezzi' => 3], $repository->riepilogo('conta'));
    }

    public function testRigheIlleggibiliNonVengonoConteggiateNeCancellate(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');
        file_put_contents($this->directory . '/conta.txt', "8001234567890\t2\r\nspazzatura\r\n\r\n");

        $esito = $repository->aggiungi('conta', '4006381333931', 1);

        self::assertSame(2, $esito['righe']);
        self::assertSame(3, $esito['pezzi']);
        self::assertStringContainsString('spazzatura', $this->contenutoGrezzo('conta'));
    }

    public function testCreareDueVolteLoStessoFileNonLoSvuota(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');
        $repository->aggiungi('conta', '8001234567890', 4);

        try {
            $repository->crea('conta');
            self::fail('la seconda creazione doveva essere rifiutata');
        } catch (InventarioFileExistsException) {
            // atteso
        }

        self::assertSame("8001234567890\t4\r\n", $this->contenutoGrezzo('conta'));
    }

    public function testScrivereSuUnFileMaiCreatoNonLoCreaDaSolo(): void
    {
        $this->expectException(InventarioFileNotFoundException::class);
        $this->repository()->aggiungi('mai-creato', '8001234567890', 1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nomiPericolosi(): iterable
    {
        yield 'risalita' => ['../../etc/passwd'];
        yield 'risalita semplice' => ['..'];
        yield 'percorso assoluto' => ['/etc/passwd'];
        yield 'punto iniziale' => ['.bashrc'];
        yield 'barra rovescia' => ['..\\windows'];
        yield 'byte nullo' => ["conta\0.txt"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nomiPericolosi')]
    public function testUnNomeFuoriDallaWhitelistNonRaggiungeIlFilesystem(string $nome): void
    {
        $this->expectException(InventarioFileNotFoundException::class);
        $this->repository()->contenuto($nome);
    }

    public function testElencoRiportaConteggiEIgnoraIFileEstranei(): void
    {
        $repository = $this->repository();
        $repository->crea('conta');
        $repository->aggiungi('conta', '8001234567890', 3);
        // File non creato dall'app: nome fuori dalla whitelist.
        file_put_contents($this->directory . '/appunti.miei.txt', "x\n");

        $elenco = $repository->elenco();

        self::assertCount(1, $elenco);
        self::assertSame('conta', $elenco[0]['nome']);
        self::assertSame(1, $elenco[0]['righe']);
        self::assertSame(3, $elenco[0]['pezzi']);
    }
}
