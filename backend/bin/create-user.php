#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Script CLI one-off per creare/aggiornare un operatore nello store
 * credenziali SQLite (separato dal DB legacy). Nessuna UI di gestione utenti
 * prevista: si rilancia questo script per aggiungere un account o per
 * reimpostarne la password.
 *
 * Uso:
 *   docker compose exec backend php bin/create-user.php <email> [--nome="Nome Cognome"]
 *
 * La password viene chiesta due volte e non compare a schermo. Non si passa
 * come argomento: finirebbe nella cronologia della shell e nello scrollback
 * del terminale, dove resta a disposizione di chiunque apra quel terminale o
 * legga un backup della home.
 *
 * La forma vecchia — <email> <password> [nome] — continua a funzionare per
 * non rompere procedure esistenti, ma stampa un avviso.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\Config;
use App\Database\AuthConnection;

const LUNGHEZZA_MINIMA = 8;
const LUNGHEZZA_CONSIGLIATA = 12;

/**
 * Legge una riga da STDIN senza mostrarla. Richiede un terminale: se non c'è
 * (esecuzione con `docker compose exec -T`, oppure input da pipe per
 * automazione) si legge comunque, ma senza poter nascondere i caratteri — e
 * lo si dice, invece di dare per scontato che siano nascosti.
 */
function leggiPassword(string $richiesta): string
{
    $sttyOriginale = @shell_exec('stty -g 2>/dev/null');
    $terminale = is_string($sttyOriginale) && trim($sttyOriginale) !== '';

    if ($terminale) {
        @shell_exec('stty -echo 2>/dev/null');
    }

    fwrite(STDERR, $richiesta);
    $riga = fgets(STDIN);

    if ($terminale) {
        @shell_exec('stty ' . trim($sttyOriginale) . ' 2>/dev/null');
        fwrite(STDERR, PHP_EOL);
    }

    if ($riga === false) {
        fwrite(STDERR, "\nNessun input ricevuto.\n");
        exit(1);
    }

    return rtrim($riga, "\r\n");
}

// --- Argomenti ---------------------------------------------------------------
$email = $argv[1] ?? null;
$nome = null;
$passwordDaArgomento = null;

if ($email === null || str_starts_with($email, '-')) {
    fwrite(STDERR, <<<TESTO
        Uso: php bin/create-user.php <email> [--nome="Nome Cognome"]

        La password viene chiesta in modo interattivo.
        Rilanciare il comando su un'email esistente ne reimposta la password.

        TESTO);
    exit(1);
}

foreach (array_slice($argv, 2) as $indice => $argomento) {
    if (str_starts_with($argomento, '--nome=')) {
        $nome = substr($argomento, strlen('--nome='));
        continue;
    }

    if (str_starts_with($argomento, '--')) {
        fwrite(STDERR, "Opzione non riconosciuta: {$argomento}\n");
        exit(1);
    }

    // Forma vecchia posizionale: <email> <password> [nome].
    if ($indice === 0) {
        $passwordDaArgomento = $argomento;
        fwrite(STDERR, <<<TESTO
            ATTENZIONE: password passata come argomento. Resta nella cronologia
            della shell e nello scrollback del terminale. Preferire la forma
            interattiva:  php bin/create-user.php {$email}
            Per ripulire la cronologia di questa sessione: history -c

            TESTO);
        continue;
    }

    $nome ??= $argomento;
}

if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    fwrite(STDERR, "Email non valida: {$email}\n");
    exit(1);
}

// --- Password ----------------------------------------------------------------
if ($passwordDaArgomento !== null) {
    $password = $passwordDaArgomento;
} else {
    $password = leggiPassword("Password per {$email}: ");
    $conferma = leggiPassword('Conferma password: ');

    if ($password !== $conferma) {
        fwrite(STDERR, "Le due password non coincidono.\n");
        exit(1);
    }
}

if (strlen($password) < LUNGHEZZA_MINIMA) {
    fwrite(STDERR, sprintf("La password deve avere almeno %d caratteri.\n", LUNGHEZZA_MINIMA));
    exit(1);
}

if (strlen($password) < LUNGHEZZA_CONSIGLIATA) {
    // Avviso e non errore: l'app è raggiungibile da internet e l'unica
    // barriera è questa password. Rate limit e fail2ban rallentano un
    // attacco a forza bruta, non lo rendono impossibile.
    fwrite(STDERR, sprintf(
        "Avviso: password di %d caratteri. Consigliati almeno %d, l'app è esposta su internet.\n",
        strlen($password),
        LUNGHEZZA_CONSIGLIATA
    ));
}

// --- Scrittura ---------------------------------------------------------------
$config = Config::fromEnvFile(dirname(__DIR__) . '/.env');
$pdo = AuthConnection::fromConfig($config);

$email = strtolower($email);
$hash = password_hash($password, PASSWORD_DEFAULT);

$esisteva = (bool) $pdo
    ->query('SELECT 1 FROM users WHERE email = ' . $pdo->quote($email))
    ->fetchColumn();

$statement = $pdo->prepare(<<<SQL
    INSERT INTO users (email, password_hash, nome, attivo)
    VALUES (:email, :hash, :nome, 1)
    ON CONFLICT(email) DO UPDATE SET
        password_hash = excluded.password_hash,
        nome = COALESCE(excluded.nome, users.nome),
        attivo = 1
    SQL);
$statement->execute(['email' => $email, 'hash' => $hash, 'nome' => $nome]);

echo $esisteva
    ? "Password reimpostata per \"{$email}\" (account riattivato se era disattivato).\n"
    : "Operatore \"{$email}\" creato.\n";
