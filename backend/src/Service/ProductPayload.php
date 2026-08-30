<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Forma con cui un articolo dell'anagrafica viene restituito al client, uguale
 * per VENDITE e INVENTARIO: le due app mostrano la stessa scheda prodotto e
 * il frontend condiviso (appendProductInfo) si aspetta le stesse chiavi.
 */
final class ProductPayload
{
    /**
     * @param array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int} $product
     * @return array<string, mixed>
     */
    public static function da(array $product): array
    {
        return [
            'fornitore' => $product['codice_fornitore'],
            'merce' => $product['codice_merce'],
            'descrizione' => $product['descrizione'],
            'prezzo_unitario' => self::euro($product['prezzo_di_vendita']),
            'codice_ean' => $product['codice_ean'],
            'esistente' => $product['esistente'],
        ];
    }

    /** I prezzi in anagrafica sono in centesimi interi. */
    public static function euro(int $cents): string
    {
        return number_format($cents / 100, 2, ',', '.');
    }
}
