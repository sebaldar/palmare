<?php

declare(strict_types=1);

namespace App\Service;

use App\Repository\InventarioFileRepositoryInterface;
use App\Repository\MerciRepositoryInterface;

/**
 * Orchestrazione del conteggio di inventario: legge l'articolo dall'anagrafica
 * del gestionale e aggiunge una riga al file di inventario scelto.
 *
 * Differenze rispetto a SaleService, tutte volute:
 * - non tocca "vendite" e non scala "merci.esistente". La giacenza del
 *   gestionale viene letta e mostrata (è il termine di paragone del
 *   conteggio) ma mai modificata: la correzione dell'inventario è una
 *   decisione che si prende dopo, sul gestionale, guardando il file.
 * - l'unica scrittura sul DB legacy è l'assegnazione di un codice EAN
 *   mancante, la stessa di VENDITE (vedi EanAssigner). L'utente MariaDB di
 *   questa applicazione ha per l'appunto SELECT sull'anagrafica e UPDATE
 *   sulla sola colonna codice_EAN: il perimetro è imposto dal database, non
 *   dal codice.
 * - niente controllo sulla lunghezza del codice articolo: quel limite nasce
 *   da vendite.codice varchar(13), e qui non si scrive su "vendite".
 *
 * Ordine delle operazioni quando l'EAN va assegnato: prima il commit sul DB,
 * poi la riga sul file. Se il file fallisce dopo il commit l'operatore
 * riscansiona e la seconda volta passa liscio, perché l'EAN ormai c'è;
 * nell'ordine inverso resterebbe un pezzo contato sotto un EAN che
 * l'anagrafica non conosce, e nessuno se ne accorgerebbe più.
 */
final class InventarioService
{
    private readonly EanAssigner $ean;

    /**
     * @param \Closure(): \PDO $connectionFactory Stessa istanza PDO
     *        (memoizzata a monte) di MerciRepository.
     */
    public function __construct(
        private readonly MerciRepositoryInterface $merci,
        private readonly InventarioFileRepositoryInterface $file,
        private readonly \Closure $connectionFactory,
        ?EanAssigner $ean = null,
    ) {
        $this->ean = $ean ?? new EanAssigner($merci);
    }

    /**
     * @param array{type: 'ean', code: string, quantita: int}|array{type: 'qr', fornitore: string, merce: string, quantita: int} $input
     * @return array<string, mixed>
     */
    public function conta(array $input, string $nomeFile): array
    {
        $product = $input['type'] === 'ean'
            ? $this->merci->findByEan($input['code'])
            : $this->merci->findByFornitoreMerce($input['fornitore'], $input['merce']);

        // Il codice EAN è la prima colonna del file: senza, la riga sarebbe
        // priva della sola chiave che il gestionale sa rileggere. È il motivo
        // per cui il flusso di correzione EAN esiste anche qui.
        //
        // Il ramo si presenta solo con i QR: una scansione per EAN ha trovato
        // l'articolo proprio grazie a quel codice, che quindi è valido.
        if (!$this->ean->isValid($product['codice_ean'])) {
            return [
                'action' => 'ean_required',
                'product' => ProductPayload::da($product),
            ];
        }

        return $this->scrivi($product, $input['quantita'], $nomeFile);
    }

    /**
     * @return array<string, mixed>
     */
    public function fixEanAndCount(
        string $fornitore,
        string $merce,
        string $ean,
        int $quantita,
        string $nomeFile,
    ): array {
        $product = $this->merci->findByFornitoreMerce($fornitore, $merce);
        $eanPrecedente = $product['codice_ean'];

        $this->ean->guardAssegnabile($eanPrecedente, $ean);

        $connection = ($this->connectionFactory)();

        try {
            $connection->beginTransaction();
            $this->ean->assegna($fornitore, $merce, $ean);
            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $e;
        }

        $product['codice_ean'] = $ean;

        $result = $this->scrivi($product, $quantita, $nomeFile);
        // Solo per l'audit trail: il valore precedente non è recuperabile dal
        // DB una volta sovrascritto (vedi InventarioController).
        $result['ean_precedente'] = $eanPrecedente;

        return $result;
    }

    /**
     * @param array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int} $product
     * @return array<string, mixed>
     */
    private function scrivi(array $product, int $quantita, string $nomeFile): array
    {
        // Nel file finisce il codice EAN **così com'è in anagrafica**, non la
        // sua forma normalizzata a 13 cifre: 1.420 articoli conservano un
        // UPC-A a 12 cifre, e per quelli una riga con lo zero davanti non
        // troverebbe corrispondenza al momento di rileggere il file dal
        // gestionale.
        $ean = (string) $product['codice_ean'];

        $esito = $this->file->aggiungi($nomeFile, $ean, $quantita);

        return [
            'action' => 'count_registered',
            'product' => ProductPayload::da($product),
            'conteggio' => [
                'file' => $nomeFile,
                'quantita' => $quantita,
                'totale_articolo' => $esito['totale_articolo'],
                'righe' => $esito['righe'],
                'pezzi' => $esito['pezzi'],
            ],
        ];
    }
}
