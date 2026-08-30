<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;
use App\Repository\ProductRepositoryInterface;

/**
 * Doppio in memoria dell'anagrafica: restituisce una riga con le stesse
 * colonne prodotte da ProductRepository::baseQuery().
 */
final class FakeProductRepository implements ProductRepositoryInterface
{
    public ?string $eanCercato = null;
    /** @var array{string, string}|null */
    public ?array $codiciCercati = null;

    /**
     * @param array<string, mixed>|null $row null = articolo inesistente
     */
    public function __construct(
        private readonly ?array $row,
        private readonly bool $ambiguo = false,
    ) {
    }

    /**
     * @param array<string, mixed> $sovrascrivi
     */
    public static function conRiga(array $sovrascrivi = []): self
    {
        return new self($sovrascrivi + [
            'fornitore' => 'DJE',
            'merce' => '00031',
            'descr_breve' => 'Articolo di prova',
            'file_immagine' => 'DJE00031.jpg',
            'ditta' => 'Djeco',
            'prezzo_di_vendita' => 1234,
            'codice_ean' => '8001234567890',
            'esistente' => 5,
        ]);
    }

    public function findByEan(string $ean): array
    {
        $this->eanCercato = $ean;

        return $this->risultato();
    }

    public function findByFornitoreMerce(string $fornitore, string $merce): array
    {
        $this->codiciCercati = [$fornitore, $merce];

        return $this->risultato();
    }

    /**
     * @return array<string, mixed>
     */
    private function risultato(): array
    {
        if ($this->ambiguo) {
            throw new MultipleProductsException();
        }

        return $this->row ?? throw new ProductNotFoundException();
    }
}
