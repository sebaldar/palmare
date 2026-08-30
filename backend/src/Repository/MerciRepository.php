<?php

declare(strict_types=1);

namespace App\Repository;

use App\Config\Config;
use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;
use App\Validation\EanNormalizer;
use PDO;

/**
 * Accesso in lettura/scrittura minimale a "merci" (DB legacy condiviso col
 * gestionale): solo i campi necessari alla registrazione di una vendita,
 * niente del join a nove tabelle che PRODOTTO usa per la scheda articolo
 * (App\Repository\ProductRepository), che legge lo stesso "merci" con tutt'altro
 * scopo.
 */
final class MerciRepository implements MerciRepositoryInterface
{
    private ?PDO $connection = null;

    /**
     * @param \Closure(): PDO $connectionFactory Connessione condivisa (stessa
     *        istanza PDO) con VenditaRepository: entrambe partecipano alla
     *        stessa transazione.
     */
    public function __construct(
        private readonly \Closure $connectionFactory,
        private readonly Config $config,
        private readonly EanNormalizer $ean = new EanNormalizer(),
    ) {
    }

    private function connection(): PDO
    {
        return $this->connection ??= ($this->connectionFactory)();
    }

    /**
     * @return array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int}
     */
    public function findByEan(string $ean): array
    {
        // Lo stesso codice a barre convive in anagrafica in due forme (UPC-A a
        // 12 cifre e la sua normalizzazione a 13, vedi EanNormalizer): si
        // cercano entrambe, invece di pretendere che i dati siano coerenti.
        // Se le due forme appartenessero ad articoli diversi la ricerca
        // restituirebbe più righe, e fetchOne rifiuta: è il comportamento
        // giusto, perché in quel caso il codice è davvero ambiguo.
        [$where, $params] = $this->inClause('codice_EAN', $this->ean->variants($ean));

        return $this->fetchOne("WHERE {$where}", $params);
    }

    /**
     * @return array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int}
     */
    public function findByFornitoreMerce(string $fornitore, string $merce): array
    {
        return $this->fetchOne(
            'WHERE codice_fornitore = :fornitore AND codice_merce = :merce',
            ['fornitore' => $fornitore, 'merce' => $merce]
        );
    }

    public function updateEan(string $fornitore, string $merce, string $ean): void
    {
        $statement = $this->connection()->prepare(
            "UPDATE {$this->config->tableMerci()} SET codice_EAN = :ean
             WHERE codice_fornitore = :fornitore AND codice_merce = :merce"
        );
        $statement->execute(['ean' => $ean, 'fornitore' => $fornitore, 'merce' => $merce]);
    }

    /**
     * GREATEST(0, …) tiene la giacenza fuori dal negativo anche quando la
     * vendita è di più pezzi di quelli a magazzino: si scala fino a zero e
     * basta. Il caso viene segnalato all'operatore da SaleService, non
     * silenziato.
     *
     * @return bool true se la giacenza è stata decrementata (riga con esistente > 0 trovata)
     */
    public function decrementEsistente(string $fornitore, string $merce, int $quantita): bool
    {
        $statement = $this->connection()->prepare(
            "UPDATE {$this->config->tableMerci()} SET esistente = GREATEST(0, esistente - :quantita)
             WHERE codice_fornitore = :fornitore AND codice_merce = :merce AND esistente > 0"
        );
        $statement->execute(['quantita' => $quantita, 'fornitore' => $fornitore, 'merce' => $merce]);

        return $statement->rowCount() > 0;
    }

    public function isEanAssignedToOther(string $ean, string $fornitore, string $merce): bool
    {
        // Entrambe le forme, come in findByEan: assegnare "0871…" a un
        // articolo mentre "871…" appartiene già a un altro creerebbe un
        // doppione che poi renderebbe ambigua ogni scansione di quel codice.
        [$where, $params] = $this->inClause('codice_EAN', $this->ean->variants($ean));

        $statement = $this->connection()->prepare(
            "SELECT 1 FROM {$this->config->tableMerci()}
             WHERE {$where} AND NOT (codice_fornitore = :fornitore AND codice_merce = :merce)
             LIMIT 1"
        );
        $statement->execute($params + ['fornitore' => $fornitore, 'merce' => $merce]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * @param list<string> $values
     * @return array{string, array<string, string>} clausola e parametri con
     *         segnaposto generati, mai valori interpolati in SQL
     */
    private function inClause(string $column, array $values): array
    {
        $placeholders = [];
        $params = [];

        foreach ($values as $i => $value) {
            $placeholders[] = ":{$column}_{$i}";
            $params["{$column}_{$i}"] = $value;
        }

        return [$column . ' IN (' . implode(', ', $placeholders) . ')', $params];
    }

    /**
     * @param array<string, string> $params
     * @return array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int}
     *
     * @throws ProductNotFoundException
     * @throws MultipleProductsException
     */
    private function fetchOne(string $where, array $params): array
    {
        $table = $this->config->tableMerci();
        $statement = $this->connection()->prepare(
            "SELECT codice_fornitore, codice_merce, descrizione, prezzo_di_vendita, codice_EAN, esistente
             FROM {$table} {$where}"
        );
        $statement->execute($params);
        $rows = $statement->fetchAll();

        if (count($rows) === 0) {
            throw new ProductNotFoundException();
        }

        if (count($rows) > 1) {
            throw new MultipleProductsException();
        }

        $row = $rows[0];

        return [
            'codice_fornitore' => (string) $row['codice_fornitore'],
            'codice_merce' => (string) $row['codice_merce'],
            'descrizione' => (string) $row['descrizione'],
            'prezzo_di_vendita' => (int) $row['prezzo_di_vendita'],
            'codice_ean' => $row['codice_EAN'] !== null ? (string) $row['codice_EAN'] : null,
            'esistente' => $row['esistente'] !== null ? (int) $row['esistente'] : null,
        ];
    }
}
