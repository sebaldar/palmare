<?php

declare(strict_types=1);

namespace App\Auth;

use App\Exception\InvalidCredentialsException;
use PDO;

final class AuthRepository
{
    private ?PDO $connection = null;

    /**
     * @param \Closure(): PDO $connectionFactory Connessione SQLite creata
     *        pigramente, solo al primo utilizzo effettivo (dopo la
     *        validazione dell'input).
     */
    public function __construct(private readonly \Closure $connectionFactory)
    {
    }

    private function connection(): PDO
    {
        return $this->connection ??= ($this->connectionFactory)();
    }

    /**
     * @return array{id: int, email: string, password_hash: string, nome: ?string}
     *
     * @throws InvalidCredentialsException
     */
    public function findActiveByEmail(string $email): array
    {
        $statement = $this->connection()->prepare(
            'SELECT id, email, password_hash, nome FROM users WHERE email = :email AND attivo = 1'
        );
        $statement->execute(['email' => strtolower($email)]);
        $row = $statement->fetch();

        if ($row === false) {
            // Nessun dettaglio su "email inesistente" vs "password errata":
            // stesso esito applicativo (InvalidCredentialsException) per
            // non permettere l'enumerazione degli account dal messaggio.
            throw new InvalidCredentialsException();
        }

        return [
            'id' => (int) $row['id'],
            'email' => (string) $row['email'],
            'password_hash' => (string) $row['password_hash'],
            'nome' => $row['nome'] !== null ? (string) $row['nome'] : null,
        ];
    }

    public function touchLastLogin(int $userId): void
    {
        $statement = $this->connection()->prepare(
            "UPDATE users SET last_login_at = datetime('now') WHERE id = :id"
        );
        $statement->execute(['id' => $userId]);
    }
}
