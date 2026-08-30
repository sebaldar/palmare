<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;

/**
 * Contratto di lettura dell'anagrafica usato da ProductController. Esiste per
 * poter esercitare la costruzione della scheda prodotto con un doppio in
 * memoria, senza una MariaDB di produzione a disposizione: la query reale è
 * una JOIN su nove tabelle legacy, riprodurla in un test direbbe qualcosa
 * sullo schema, non sul comportamento dell'applicazione.
 */
interface ProductRepositoryInterface
{
    /**
     * @return array<string, mixed> riga dell'anagrafica, colonne come da
     *         ProductRepository::baseQuery()
     *
     * @throws ProductNotFoundException
     * @throws MultipleProductsException
     */
    public function findByEan(string $ean): array;

    /**
     * @return array<string, mixed>
     *
     * @throws ProductNotFoundException
     * @throws MultipleProductsException
     */
    public function findByFornitoreMerce(string $fornitore, string $merce): array;
}
