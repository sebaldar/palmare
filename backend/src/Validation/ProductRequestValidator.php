<?php

declare(strict_types=1);

namespace App\Validation;

use App\Exception\ValidationException;
use App\Http\Request;

/**
 * Codice scansionato per la sola consultazione (PRODOTTO).
 *
 * Volutamente distinto da ScanRequestValidator, che gli somiglia molto: quello
 * pretende anche una quantità, perché VENDITE e INVENTARIO scrivono un numero
 * di pezzi. Qui una quantità non significa nulla, e accettarla come campo
 * ignorato sarebbe peggio che non averla — chi legge il codice si chiederebbe
 * dove va a finire. Le venti righe in comune sono il prezzo di due contratti
 * di ingresso leggibili; la parte che conta davvero, la normalizzazione dei
 * codici, è condivisa (EanNormalizer, ProductCodeNormalizer).
 */
final class ProductRequestValidator
{
    public function __construct(
        private readonly ProductCodeNormalizer $codici = new ProductCodeNormalizer(),
        private readonly EanNormalizer $ean = new EanNormalizer(),
    ) {
    }

    /**
     * @return array{type: 'ean', code: string}|array{type: 'qr', fornitore: string, merce: string}
     */
    public function validate(Request $request): array
    {
        $type = $request->input('type');

        if ($type === 'ean') {
            $code = $this->ean->normalize($request->input('code'));
            if ($code === null) {
                throw new ValidationException('Codice EAN non valido.');
            }

            return ['type' => 'ean', 'code' => $code];
        }

        if ($type === 'qr') {
            // codice_fornitore/codice_merce sono codici alfanumerici (es.
            // "DJE"), non necessariamente numerici: niente cast a int, o si
            // perderebbero sigle alfabetiche e zeri iniziali.
            $fornitore = $this->codici->normalize(
                $request->input('fornitore'),
                ProductCodeNormalizer::MAX_FORNITORE
            );
            $merce = $this->codici->normalize(
                $request->input('merce'),
                ProductCodeNormalizer::MAX_MERCE
            );

            if ($fornitore === null || $merce === null) {
                throw new ValidationException('Parametri fornitore/merce non validi.');
            }

            return ['type' => 'qr', 'fornitore' => $fornitore, 'merce' => $merce];
        }

        throw new ValidationException('Tipo non valido.');
    }
}
