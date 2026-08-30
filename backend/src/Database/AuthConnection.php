<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use PDO;
use PDOException;

/**
 * Factory PDO verso lo store SQLite locale: credenziali operatore e chiavi di
 * idempotenza. Deliberatamente separato dal DB legacy condiviso
 * (gestionale): sono stato applicativo, non dati del gestionale.
 * Il file vive su un volume Docker dedicato e scrivibile (unica eccezione,
 * insieme ai log, al filesystem "read_only" del container backend).
 */
final class AuthConnection
{
    public static function fromConfig(Config $config): PDO
    {
        $path = $config->authSqlitePath();
        $dir = dirname($path);

        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new PDOException(sprintf('Impossibile creare la directory "%s" per lo store credenziali.', $dir));
        }

        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        // Lo stesso file è aperto da due container (VENDITE e INVENTARIO
        // condividono il volume "auth_data"): con WAL i lettori non bloccano
        // lo scrittore, ma due scritture sovrapposte — un login e una
        // prenotazione di chiave di idempotenza nello stesso istante — senza
        // busy_timeout falliscono SUBITO con SQLITE_BUSY, cioè con un errore
        // 500 in faccia all'operatore invece di un'attesa di pochi
        // millisecondi.
        $pdo->exec('PRAGMA busy_timeout = 5000');

        self::bootstrapSchema($pdo);

        return $pdo;
    }

    private static function bootstrapSchema(PDO $pdo): void
    {
        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                email TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                nome TEXT,
                attivo INTEGER NOT NULL DEFAULT 1,
                created_at TEXT NOT NULL DEFAULT (datetime('now')),
                last_login_at TEXT
            )
            SQL);

        // Chiavi di idempotenza delle scritture (vedi App\Service\IdempotencyStore).
        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS idempotenza (
                chiave TEXT PRIMARY KEY,
                user_id INTEGER NOT NULL,
                endpoint TEXT NOT NULL,
                stato TEXT NOT NULL,
                risposta TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now'))
            )
            SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_idempotenza_created ON idempotenza (created_at)');
    }
}
