<?php

declare(strict_types=1);

namespace App\Tests;

use App\Repository\VenditaRepositoryInterface;

/**
 * Doppio in memoria di VenditaRepository (vedi FakeMerciRepository).
 */
final class FakeVenditaRepository implements VenditaRepositoryInterface
{
    public int $lockAcquisiti = 0;
    public int $lockRilasciati = 0;
    public int $upsert = 0;
    public ?int $quantitaRegistrata = null;

    public function __construct(private readonly int $numeroRisultante = 1)
    {
    }

    public function acquireDailyLock(string $fornitore, string $codice): void
    {
        $this->lockAcquisiti++;
    }

    public function releaseDailyLock(string $fornitore, string $codice): void
    {
        $this->lockRilasciati++;
    }

    public function upsertToday(string $fornitore, string $codice, int $prezzoUnitarioCents, int $quantita): array
    {
        $this->upsert++;
        $this->quantitaRegistrata = $quantita;

        return ['numero' => $this->numeroRisultante, 'importo' => $prezzoUnitarioCents];
    }
}
