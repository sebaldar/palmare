<?php

declare(strict_types=1);

namespace App\Validation;

use App\Exception\ValidationException;
use App\Http\Request;

final class ScanRequestValidator
{
    public function __construct(
        private readonly ProductCodeNormalizer $codici = new ProductCodeNormalizer(),
        private readonly QuantitaNormalizer $quantita = new QuantitaNormalizer(),
        private readonly EanNormalizer $ean = new EanNormalizer(),
    ) {
    }

    /**
     * @return array{type: 'ean', code: string, quantita: int}|array{type: 'qr', fornitore: string, merce: string, quantita: int}
     */
    public function validate(Request $request): array
    {
        $type = $request->input('type');
        $quantita = $this->quantita->normalize($request->input('quantita'));

        if ($quantita === null) {
            throw new ValidationException('Quantità non valida.');
        }

        if ($type === 'ean') {
            $code = $this->ean->normalize($request->input('code'));
            if ($code === null) {
                throw new ValidationException('Codice EAN non valido.');
            }

            return ['type' => 'ean', 'code' => $code, 'quantita' => $quantita];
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

            return ['type' => 'qr', 'fornitore' => $fornitore, 'merce' => $merce, 'quantita' => $quantita];
        }

        throw new ValidationException('Tipo non valido.');
    }
}
