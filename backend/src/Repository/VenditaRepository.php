<?php

declare(strict_types=1);

namespace App\Repository;

use App\Config\Config;
use App\Exception\LockTimeoutException;
use App\Logging\Logger;
use PDO;

/**
 * Scrittura su "vendite" (DB legacy condiviso). La tabella non ha chiave
 * primaria né indici (schema legacy invariato salvo la migrazione additiva
 * in sql/001_add_indexes.sql): senza un vincolo di unicità, due scansioni
 * concorrenti sullo stesso prodotto/giorno potrebbero entrambe eseguire
 * l'INSERT invece di UPDATE+1. GET_LOCK/RELEASE_LOCK serializzano l'accesso
 * a livello applicativo sulla stessa combinazione fornitore/codice/giorno,
 * indipendentemente dagli indici disponibili.
 */
final class VenditaRepository implements VenditaRepositoryInterface
{
    private const LOCK_TIMEOUT_SECONDS = 5;

    private ?PDO $connection = null;

    /**
     * @param \Closure(): PDO $connectionFactory Stessa istanza PDO condivisa
     *        con MerciRepository: upsert vendita e decremento giacenza
     *        avvengono nella stessa transazione.
     */
    public function __construct(
        private readonly \Closure $connectionFactory,
        private readonly Config $config,
        private readonly Logger $logger,
    ) {
    }

    private function connection(): PDO
    {
        return $this->connection ??= ($this->connectionFactory)();
    }

    /**
     * @throws LockTimeoutException
     */
    public function acquireDailyLock(string $fornitore, string $codice): void
    {
        $name = $this->lockName($fornitore, $codice);
        $statement = $this->connection()->prepare('SELECT GET_LOCK(:name, :timeout)');
        $statement->execute(['name' => $name, 'timeout' => self::LOCK_TIMEOUT_SECONDS]);

        if ((int) $statement->fetchColumn() !== 1) {
            throw new LockTimeoutException();
        }
    }

    public function releaseDailyLock(string $fornitore, string $codice): void
    {
        $statement = $this->connection()->prepare('SELECT RELEASE_LOCK(:name)');
        $statement->execute(['name' => $this->lockName($fornitore, $codice)]);
    }

    /**
     * Incrementa di $quantita la vendita odierna per (canale_fiscale=IT,
     * fornitore, codice), creando la riga se non esiste ancora. L'importo
     * viene fissato solo alla creazione (prezzo unitario, **non** moltiplicato
     * per la quantità) e non risommato sugli incrementi successivi, per
     * decisione esplicita del gestionale: "numero" conta i pezzi, "importo"
     * resta il prezzo del singolo.
     *
     * @return array{numero: int, importo: int}
     */
    public function upsertToday(string $fornitore, string $codice, int $prezzoUnitarioCents, int $quantita): array
    {
        $table = $this->config->tableVendite();
        $connection = $this->connection();

        $select = $connection->prepare(
            "SELECT numero, importo FROM {$table}
             WHERE canale_fiscale = 'IT' AND data = CURDATE() AND fornitore = :fornitore AND codice = :codice
             FOR UPDATE"
        );
        $select->execute(['fornitore' => $fornitore, 'codice' => $codice]);
        $rows = $select->fetchAll();

        if (count($rows) > 0) {
            if (count($rows) > 1) {
                // La tabella non ha un vincolo di unicità e contiene righe
                // duplicate sulla stessa chiave logica scritte da altri
                // flussi del gestionale (47.165 casi storici, l'ultimo nel
                // luglio 2026). L'UPDATE qui sotto è limitato a una riga
                // proprio per non incrementarle tutte in una volta, ma il
                // caso va segnalato: il totale del giorno per quell'articolo
                // non è più leggibile da una riga sola.
                $this->logger->warning('Righe vendita duplicate sulla stessa chiave', [
                    'fornitore' => $fornitore,
                    'codice' => $codice,
                    'righe' => count($rows),
                ]);
            }

            $existing = $rows[0];
            $numero = (int) $existing['numero'] + $quantita;

            // Senza chiave primaria l'unico modo di puntare alla riga appena
            // letta è vincolare anche il valore corrente di "numero" e
            // fermarsi alla prima: così l'incremento restituito
            // all'operatore corrisponde davvero alla riga aggiornata.
            $update = $connection->prepare(
                "UPDATE {$table} SET numero = numero + :quantita
                 WHERE canale_fiscale = 'IT' AND data = CURDATE() AND fornitore = :fornitore AND codice = :codice
                   AND numero = :numero
                 LIMIT 1"
            );
            $update->execute([
                'quantita' => $quantita,
                'fornitore' => $fornitore,
                'codice' => $codice,
                'numero' => (int) $existing['numero'],
            ]);

            if ($update->rowCount() !== 1) {
                // Non può accadere con il lock applicativo e il FOR UPDATE
                // attivi: se accade, la riga è cambiata sotto di noi ed è
                // meglio annullare che registrare un numero sbagliato.
                throw new \RuntimeException('Aggiornamento vendita non applicato: riga modificata da un altro processo.');
            }

            return ['numero' => $numero, 'importo' => (int) $existing['importo']];
        }

        $insert = $connection->prepare(
            "INSERT INTO {$table} (canale_fiscale, data, fornitore, codice, numero, importo)
             VALUES ('IT', CURDATE(), :fornitore, :codice, :quantita, :importo)"
        );
        $insert->execute([
            'fornitore' => $fornitore,
            'codice' => $codice,
            'quantita' => $quantita,
            'importo' => $prezzoUnitarioCents,
        ]);

        return ['numero' => $quantita, 'importo' => $prezzoUnitarioCents];
    }

    private function lockName(string $fornitore, string $codice): string
    {
        // GET_LOCK ammette nomi fino a 64 caratteri: si usa un hash per
        // restare ben al di sotto del limite indipendentemente dalla
        // lunghezza reale di fornitore/codice.
        return 'vendite_' . md5($fornitore . '|' . $codice . '|' . date('Y-m-d'));
    }
}
