<?php

declare(strict_types=1);

namespace App\Tests;

use App\Exception\InventarioFileNotFoundException;
use App\Exception\InventarioWriteException;
use App\Repository\InventarioFileRepositoryInterface;

/**
 * Doppio in memoria del file di inventario: permette di esercitare le regole
 * di conteggio senza toccare il filesystem, registrando quali righe sarebbero
 * state scritte e in quale ordine.
 */
final class FakeInventarioFileRepository implements InventarioFileRepositoryInterface
{
    /** @var list<array{file: string, ean: string, numero: int}> */
    public array $righe = [];

    public bool $scritturaFallisce = false;
    public bool $fileEsiste = true;

    public function elenco(): array
    {
        return [];
    }

    public function esiste(string $nome): bool
    {
        return $this->fileEsiste;
    }

    public function crea(string $nome): void
    {
    }

    public function aggiungi(string $nome, string $ean, int $numero): array
    {
        if (!$this->fileEsiste) {
            throw new InventarioFileNotFoundException();
        }

        if ($this->scritturaFallisce) {
            throw new InventarioWriteException('scrittura non riuscita');
        }

        $this->righe[] = ['file' => $nome, 'ean' => $ean, 'numero' => $numero];

        $totaleArticolo = 0;
        $pezzi = 0;
        foreach ($this->righe as $riga) {
            $pezzi += $riga['numero'];
            if ($riga['ean'] === $ean) {
                $totaleArticolo += $riga['numero'];
            }
        }

        return ['righe' => count($this->righe), 'pezzi' => $pezzi, 'totale_articolo' => $totaleArticolo];
    }

    public function riepilogo(string $nome): array
    {
        return ['righe' => count($this->righe), 'pezzi' => array_sum(array_column($this->righe, 'numero'))];
    }

    public function contenuto(string $nome): string
    {
        $contenuto = '';
        foreach ($this->righe as $riga) {
            $contenuto .= $riga['ean'] . "\t" . $riga['numero'] . "\r\n";
        }

        return $contenuto;
    }
}
