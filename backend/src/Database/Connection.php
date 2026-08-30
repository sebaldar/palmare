<?php

declare(strict_types=1);

namespace App\Database;

use App\Config\Config;
use App\Exception\DatabaseUnavailableException;
use PDO;
use PDOException;

/**
 * Factory PDO verso MariaDB remoto (DB legacy condiviso col gestionale), con
 * supporto TLS configurabile via .env (DB_SSL / DB_SSL_CA). Con DB_SSL=false
 * si assume che il traffico transiti gia' dentro la mesh WireGuard (rete
 * fidata).
 */
final class Connection
{
    public static function fromConfig(Config $config): PDO
    {
        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $config->dbHost(),
            $config->dbPort(),
            $config->dbDatabase(),
            $config->dbCharset()
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Il DB è remoto e raggiunto via Internet: senza timeout esplicito
            // un host irraggiungibile blocca il worker PHP-FPM a tempo
            // indeterminato (max_execution_time non conta le attese di I/O).
            // Con pm.max_children = 10 bastano dieci richieste per rendere
            // inutilizzabile anche la sola schermata di login.
            PDO::ATTR_TIMEOUT => $config->dbConnectTimeout(),
        ];

        if ($config->dbSsl()) {
            // Il CA custom è opzionale: se non impostato (es. certificato
            // server firmato da una CA pubblica), la verifica ricade sul
            // trust store di sistema.
            if ($config->dbSslCa() !== null) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $config->dbSslCa();
            }
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }

        try {
            return new PDO($dsn, $config->dbUsername(), $config->dbPassword(), $options);
        } catch (PDOException $e) {
            // Tipo dedicato: il fallimento è certamente avvenuto prima di
            // qualunque scrittura, quindi una chiave di idempotenza già
            // prenotata può essere liberata (vedi DatabaseUnavailableException).
            throw new DatabaseUnavailableException('Impossibile connettersi al database.', (int) $e->getCode(), $e);
        }
    }
}
