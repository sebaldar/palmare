<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\LockTimeoutException;

/**
 * Contratto di scrittura su "vendite" usato da SaleService (vedi
 * MerciRepositoryInterface per il motivo).
 */
interface VenditaRepositoryInterface
{
    /**
     * @throws LockTimeoutException
     */
    public function acquireDailyLock(string $fornitore, string $codice): void;

    public function releaseDailyLock(string $fornitore, string $codice): void;

    /**
     * @return array{numero: int, importo: int}
     */
    public function upsertToday(string $fornitore, string $codice, int $prezzoUnitarioCents, int $quantita): array;
}
