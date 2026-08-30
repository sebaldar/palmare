<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Connessione al DB legacy non stabilita: host irraggiungibile, credenziali
 * rifiutate, timeout.
 *
 * Il tipo è distinto da una PDOException qualsiasi proprio perché segnala un
 * fallimento avvenuto **prima** di qualunque scrittura: la chiave di
 * idempotenza può essere liberata senza rischio di duplicare una vendita,
 * mentre un errore PDO sollevato a transazione avviata lascia lo stato
 * incerto e la chiave prenotata.
 */
final class DatabaseUnavailableException extends \RuntimeException
{
}
