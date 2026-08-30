<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\RequestInProgressException;
use PDO;

/**
 * Deduplicazione delle richieste di scrittura tramite chiave di idempotenza
 * fornita dal client (una per scansione).
 *
 * Perché serve: "vendite" non ha alcun vincolo di unicità sfruttabile e la
 * registrazione non è annullabile dall'app. Senza chiave, un retry dopo un
 * timeout di rete — scenario ordinario su rete mobile in negozio — registra
 * la vendita una seconda volta e decrementa la giacenza due volte, con
 * correzione possibile solo via SQL manuale sul gestionale.
 *
 * Lo store vive sullo SQLite locale (stesso volume delle credenziali), non
 * sul DB legacy: è stato applicativo, non dato del gestionale. Non essendo
 * transazionale con MariaDB, la sequenza è deliberatamente "prenota → esegui
 * → registra l'esito": se il processo muore fra il commit della vendita e la
 * scrittura dell'esito, la chiave resta "in_corso" e un retry riceve 409
 * invece di duplicare la vendita. Fallire è preferibile a raddoppiare.
 */
final class IdempotencyStore
{
    /** Le chiavi più vecchie non servono più: una scansione si ritenta in secondi, non in ore. */
    private const RETENTION_HOURS = 24;

    private ?PDO $connection = null;

    /**
     * @param \Closure(): PDO $connectionFactory Connessione SQLite creata
     *        pigramente, come per AuthRepository.
     */
    public function __construct(private readonly \Closure $connectionFactory)
    {
    }

    private function connection(): PDO
    {
        return $this->connection ??= ($this->connectionFactory)();
    }

    /**
     * Prenota la chiave per questa richiesta.
     *
     * @return array<string, mixed>|null L'esito già registrato in precedenza
     *         (il chiamante deve restituirlo tale e quale), oppure null se la
     *         chiave è nuova e l'operazione va eseguita.
     *
     * @throws RequestInProgressException Chiave prenotata ma senza esito:
     *         una richiesta identica è in corso o è morta a metà.
     */
    public function reserve(string $key, int $userId, string $endpoint): ?array
    {
        $connection = $this->connection();

        $insert = $connection->prepare(
            "INSERT OR IGNORE INTO idempotenza (chiave, user_id, endpoint, stato)
             VALUES (:chiave, :user_id, :endpoint, 'in_corso')"
        );
        $insert->execute(['chiave' => $key, 'user_id' => $userId, 'endpoint' => $endpoint]);

        if ($insert->rowCount() === 1) {
            $this->purgeExpired();

            return null;
        }

        $select = $connection->prepare('SELECT stato, risposta FROM idempotenza WHERE chiave = :chiave');
        $select->execute(['chiave' => $key]);
        $row = $select->fetch();

        if ($row === false) {
            // Riga sparita fra INSERT OR IGNORE e SELECT (purge concorrente):
            // caso limite, si tratta come chiave nuova.
            return null;
        }

        if ($row['stato'] !== 'completata' || $row['risposta'] === null) {
            throw new RequestInProgressException();
        }

        $decoded = json_decode((string) $row['risposta'], true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $result
     */
    public function complete(string $key, array $result): void
    {
        $statement = $this->connection()->prepare(
            "UPDATE idempotenza SET stato = 'completata', risposta = :risposta WHERE chiave = :chiave"
        );
        $statement->execute([
            'chiave' => $key,
            'risposta' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ]);
    }

    /**
     * Libera la prenotazione quando è certo che nulla sia stato scritto sul
     * DB legacy (errori applicativi noti: prodotto inesistente, giacenza a
     * zero, EAN già assegnato...). Così l'operatore può ritentare la stessa
     * scansione dopo aver risolto il problema.
     */
    public function release(string $key): void
    {
        $statement = $this->connection()->prepare(
            "DELETE FROM idempotenza WHERE chiave = :chiave AND stato = 'in_corso'"
        );
        $statement->execute(['chiave' => $key]);
    }

    private function purgeExpired(): void
    {
        $this->connection()->exec(
            "DELETE FROM idempotenza WHERE created_at < datetime('now', '-" . self::RETENTION_HOURS . " hours')"
        );
    }
}
