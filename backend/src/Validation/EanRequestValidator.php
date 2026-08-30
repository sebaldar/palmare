<?php

declare(strict_types=1);

namespace App\Validation;

use App\Exception\ValidationException;
use App\Http\Request;

final class EanRequestValidator
{
    public function __construct(
        private readonly ProductCodeNormalizer $codici = new ProductCodeNormalizer(),
        private readonly QuantitaNormalizer $quantita = new QuantitaNormalizer(),
        private readonly EanNormalizer $eanNormalizer = new EanNormalizer(),
    ) {
    }

    /**
     * @return array{fornitore: string, merce: string, ean: string, quantita: int}
     */
    public function validate(Request $request): array
    {
        $fornitore = $this->codici->normalize(
            $request->input('fornitore'),
            ProductCodeNormalizer::MAX_FORNITORE
        );
        $merce = $this->codici->normalize(
            $request->input('merce'),
            ProductCodeNormalizer::MAX_MERCE
        );
        // Anche qui l'UPC-A viene portato a 13 cifre: in anagrafica ci finisce
        // la forma canonica, coerente con i 62.396 codici già memorizzati così.
        $ean = $this->eanNormalizer->normalize($request->input('ean'));
        $quantita = $this->quantita->normalize($request->input('quantita'));

        if ($fornitore === null || $merce === null) {
            throw new ValidationException('Parametri fornitore/merce non validi.');
        }

        if ($ean === null) {
            throw new ValidationException('Codice EAN non valido.');
        }

        if ($quantita === null) {
            throw new ValidationException('Quantità non valida.');
        }

        return ['fornitore' => $fornitore, 'merce' => $merce, 'ean' => $ean, 'quantita' => $quantita];
    }
}
