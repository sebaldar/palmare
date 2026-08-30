<?php

declare(strict_types=1);

namespace App\Http;

use App\Logging\Logger;
use Throwable;

/**
 * Gestione centralizzata delle eccezioni/errori PHP: log su file, nessun
 * dettaglio esposto all'utente (risposta JSON generica INTERNAL_ERROR).
 */
final class ErrorHandler
{
    public static function register(Logger $logger): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use ($logger): bool {
            // Rispetta l'operatore "@". Dalla 8.0 il "@" non azzera più
            // error_reporting come faceva in PHP 7: lo riduce a una maschera
            // fissa di soli errori fatali — e un gestore personalizzato viene
            // invocato COMUNQUE. Senza questo controllo il "@" non sopprime
            // proprio nulla, e ogni tentativo previsto e già gestito nel
            // codice (creare un file che esiste, aprirne uno che non c'è,
            // mkdir su una directory creata nel frattempo da un'altra
            // richiesta) finisce nel log come ERROR.
            //
            // Non è solo rumore: con LOG_LEVEL=info quel file è l'audit trail,
            // e righe ERROR per situazioni normali rendono impossibile
            // distinguere a colpo d'occhio un guasto vero.
            if ((error_reporting() & $severity) === 0) {
                return true;
            }

            $logger->error($message, ['file' => $file, 'line' => $line, 'severity' => $severity]);

            return true;
        });

        set_exception_handler(static function (Throwable $e) use ($logger): void {
            $logger->error($e->getMessage(), [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                // Causa originale (es. dettaglio reale dell'errore PDO):
                // indispensabile in produzione per distinguere host
                // irraggiungibile, credenziali errate, ecc. dietro lo
                // stesso messaggio generico "Impossibile connettersi...".
                'caused_by' => $e->getPrevious()?->getMessage(),
            ]);

            Response::internalError()->send();
        });
    }
}
