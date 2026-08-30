<?php

declare(strict_types=1);

namespace App\Tests;

use App\Database\AuthConnection;
use App\Exception\RequestInProgressException;
use App\Service\IdempotencyStore;
use PHPUnit\Framework\TestCase;

final class IdempotencyStoreTest extends TestCase
{
    private string $dbPath;
    private IdempotencyStore $store;

    protected function setUp(): void
    {
        // File temporaneo e non :memory:, perché lo schema viene creato da
        // AuthConnection e più connessioni devono vedere la stessa tabella.
        $this->dbPath = sys_get_temp_dir() . '/vendite-test-' . bin2hex(random_bytes(6)) . '.sqlite';
        $pdo = AuthConnection::fromConfig(TestConfig::withAuthPath($this->dbPath));
        $this->store = new IdempotencyStore(static fn (): \PDO => $pdo);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dbPath . '*') ?: [] as $file) {
            @unlink($file);
        }
    }

    public function testPrimaChiamataProcede(): void
    {
        self::assertNull($this->store->reserve('chiave-1', 1, 'vendita'));
    }

    public function testRipetizioneDopoIlCompletamentoRestituisceLEsitoOriginale(): void
    {
        $this->store->reserve('chiave-1', 1, 'vendita');
        $this->store->complete('chiave-1', ['action' => 'sale_registered', 'vendita' => ['numero_oggi' => 3]]);

        $ripetuta = $this->store->reserve('chiave-1', 1, 'vendita');

        self::assertSame(['action' => 'sale_registered', 'vendita' => ['numero_oggi' => 3]], $ripetuta);
    }

    public function testRipetizioneMentreLaPrimaEInCorsoVieneRifiutata(): void
    {
        $this->store->reserve('chiave-1', 1, 'vendita');

        // Nessun esito registrato: la richiesta precedente è ancora in volo o
        // si è interrotta dopo il commit. Rifiutare è l'unico comportamento
        // sicuro, perché ripetere potrebbe duplicare la vendita.
        $this->expectException(RequestInProgressException::class);
        $this->store->reserve('chiave-1', 1, 'vendita');
    }

    public function testDopoUnErroreApplicativoLaChiaveTornaRiutilizzabile(): void
    {
        $this->store->reserve('chiave-1', 1, 'vendita');
        $this->store->release('chiave-1');

        self::assertNull($this->store->reserve('chiave-1', 1, 'vendita'));
    }

    public function testReleaseNonCancellaUnEsitoGiaRegistrato(): void
    {
        $this->store->reserve('chiave-1', 1, 'vendita');
        $this->store->complete('chiave-1', ['action' => 'sale_registered']);
        $this->store->release('chiave-1');

        self::assertSame(['action' => 'sale_registered'], $this->store->reserve('chiave-1', 1, 'vendita'));
    }

    public function testChiaviDiverseNonSiInfluenzano(): void
    {
        $this->store->reserve('chiave-1', 1, 'vendita');
        $this->store->complete('chiave-1', ['action' => 'sale_registered']);

        self::assertNull($this->store->reserve('chiave-2', 1, 'vendita'));
    }
}
