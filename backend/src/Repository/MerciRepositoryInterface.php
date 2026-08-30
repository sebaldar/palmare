<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;

/**
 * Contratto di accesso a "merci" usato da SaleService. Esiste per poter
 * esercitare le regole di vendita con dei doppi in test, senza una MariaDB
 * di produzione a disposizione.
 *
 * @phpstan-type Prodotto array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int}
 */
interface MerciRepositoryInterface
{
    /**
     * @return Prodotto
     *
     * @throws ProductNotFoundException
     * @throws MultipleProductsException
     */
    public function findByEan(string $ean): array;

    /**
     * @return Prodotto
     *
     * @throws ProductNotFoundException
     * @throws MultipleProductsException
     */
    public function findByFornitoreMerce(string $fornitore, string $merce): array;

    public function updateEan(string $fornitore, string $merce, string $ean): void;

    /**
     * Scala la giacenza di $quantita pezzi, fermandosi a zero.
     *
     * @return bool true se la giacenza è stata decrementata (riga con esistente > 0 trovata)
     */
    public function decrementEsistente(string $fornitore, string $merce, int $quantita): bool;

    public function isEanAssignedToOther(string $ean, string $fornitore, string $merce): bool;
}
