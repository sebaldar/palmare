<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\ProductNotFoundException;
use App\Repository\MerciRepositoryInterface;

/**
 * Doppio in memoria di MerciRepository: permette di esercitare le regole di
 * vendita senza una MariaDB, registrando quali scritture sarebbero avvenute.
 */
final class FakeMerciRepository implements MerciRepositoryInterface
{
    /** @var array<string, mixed>|null */
    public ?array $eanAggiornato = null;
    public int $decrementi = 0;
    public ?int $quantitaScalata = null;
    public bool $eanAssegnatoAdAltri = false;
    public bool $giacenzaDecrementabile = true;

    /**
     * @param array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int}|null $product
     */
    public function __construct(private readonly ?array $product)
    {
    }

    public static function conProdotto(
        string $fornitore = 'DJE',
        string $merce = '00031',
        ?string $ean = '8001234567890',
        ?int $esistente = 5,
        int $prezzo = 1234,
    ): self {
        return new self([
            'codice_fornitore' => $fornitore,
            'codice_merce' => $merce,
            'descrizione' => 'Articolo di prova',
            'prezzo_di_vendita' => $prezzo,
            'codice_ean' => $ean,
            'esistente' => $esistente,
        ]);
    }

    public function findByEan(string $ean): array
    {
        return $this->product ?? throw new ProductNotFoundException();
    }

    public function findByFornitoreMerce(string $fornitore, string $merce): array
    {
        return $this->product ?? throw new ProductNotFoundException();
    }

    public function updateEan(string $fornitore, string $merce, string $ean): void
    {
        $this->eanAggiornato = ['fornitore' => $fornitore, 'merce' => $merce, 'ean' => $ean];
    }

    public function decrementEsistente(string $fornitore, string $merce, int $quantita): bool
    {
        if (!$this->giacenzaDecrementabile) {
            return false;
        }

        $this->decrementi++;
        $this->quantitaScalata = $quantita;

        return true;
    }

    public function isEanAssignedToOther(string $ean, string $fornitore, string $merce): bool
    {
        return $this->eanAssegnatoAdAltri;
    }
}
