<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * Scrittura sul file di inventario non riuscita o riuscita solo in parte.
 * Non viene mai silenziata: il pezzo scansionato non risulta contato e
 * l'operatore deve saperlo subito, mentre ha ancora l'articolo in mano.
 */
final class InventarioWriteException extends \RuntimeException
{
}
