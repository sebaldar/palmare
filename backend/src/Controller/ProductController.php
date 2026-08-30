<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\Config;
use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;
use App\Exception\ValidationException;
use App\Http\Request;
use App\Http\Response;
use App\Repository\ProductRepositoryInterface;
use App\Validation\ProductRequestValidator;

/**
 * Scheda articolo in sola consultazione: l'unica rotta di PRODOTTO.
 *
 * Il payload NON passa da App\Service\ProductPayload, che serve VENDITE e
 * INVENTARIO: quelle mostrano l'articolo per confermare un'operazione di
 * scrittura, questa lo mostra e basta, con immagine, ditta e descrizione
 * commerciale che alle altre due non servono. Sono due schede diverse, non la
 * stessa scheda con campi in più.
 */
final class ProductController
{
    public function __construct(
        private readonly ProductRepositoryInterface $repository,
        private readonly Config $config,
        private readonly ProductRequestValidator $validator = new ProductRequestValidator(),
    ) {
    }

    public function handleProductLookup(Request $request): Response
    {
        try {
            $input = $this->validator->validate($request);
        } catch (ValidationException) {
            return Response::invalidInput();
        }

        try {
            $row = $input['type'] === 'ean'
                ? $this->repository->findByEan($input['code'])
                : $this->repository->findByFornitoreMerce($input['fornitore'], $input['merce']);
        } catch (ProductNotFoundException) {
            return Response::notFound();
        } catch (MultipleProductsException) {
            return Response::multipleProducts();
        }

        return Response::productCard($this->toProductPayload($row));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function toProductPayload(array $row): array
    {
        // "prezzo_offline" = prezzo di vendita in negozio fisico (colonna
        // legacy "prezzo_di_vendita"), distinto da "prezzo_di_vendita_web".
        $cents = (int) $row['prezzo_di_vendita'];
        // file_immagine arriva da extmerci (LEFT JOIN): il prodotto esiste
        // già se c'è il solo record in merci, quindi può essere assente —
        // niente URL immagine in quel caso, il frontend mostra un placeholder.
        $fileImmagine = $row['file_immagine'] !== null ? (string) $row['file_immagine'] : null;

        return [
            'fornitore' => (string) $row['fornitore'],
            'merce' => (string) $row['merce'],
            'descr_breve' => (string) $row['descr_breve'],
            'file_immagine' => $fileImmagine,
            'immagine_url' => $fileImmagine !== null
                ? $this->config->imgBaseUrl() . $row['fornitore'] . '/' . $fileImmagine
                : null,
            'ditta' => (string) $row['ditta'],
            'prezzo_offline' => number_format($cents / 100, 2, ',', '.'),
            'codice_ean' => (string) $row['codice_ean'],
            'esistente' => $row['esistente'] !== null ? (int) $row['esistente'] : null,
        ];
    }
}
