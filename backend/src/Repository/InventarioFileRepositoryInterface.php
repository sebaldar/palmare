<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\InventarioFileExistsException;
use App\Exception\InventarioFileNotFoundException;
use App\Exception\InventarioWriteException;

/**
 * Contratto di accesso ai file di inventario. Esiste per poter esercitare
 * InventarioService con un doppio in memoria, senza toccare il filesystem.
 *
 * @phpstan-type Riepilogo array{righe: int, pezzi: int}
 */
interface InventarioFileRepositoryInterface
{
    /**
     * @return list<array{nome: string, righe: int, pezzi: int, aggiornato_il: string}>
     */
    public function elenco(): array;

    public function esiste(string $nome): bool;

    /**
     * @throws InventarioFileExistsException
     * @throws InventarioWriteException
     */
    public function crea(string $nome): void;

    /**
     * Aggiunge una riga in fondo al file e restituisce la situazione
     * aggiornata, calcolata sotto lo stesso lock della scrittura.
     *
     * @return array{righe: int, pezzi: int, totale_articolo: int}
     *
     * @throws InventarioFileNotFoundException
     * @throws InventarioWriteException
     */
    public function aggiungi(string $nome, string $ean, int $numero): array;

    /**
     * @return array{righe: int, pezzi: int}
     *
     * @throws InventarioFileNotFoundException
     */
    public function riepilogo(string $nome): array;

    /**
     * @throws InventarioFileNotFoundException
     */
    public function contenuto(string $nome): string;
}
