<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\CodeTooLongException;
use App\Repository\MerciRepositoryInterface;
use App\Repository\VenditaRepositoryInterface;

/**
 * Orchestrazione della registrazione vendita: unisce MerciRepository e
 * VenditaRepository nella stessa transazione MariaDB (le due tabelle
 * appartengono allo stesso DB legacy condiviso col gestionale). Regole
 * applicative concordate col gestionale:
 * - vendite.codice = merci.codice_merce, vendite.fornitore = merci.codice_fornitore;
 * - canale_fiscale sempre 'IT';
 * - su incremento di una vendita già registrata oggi, importo resta il
 *   prezzo unitario fissato alla creazione (non risommato);
 * - una scansione può registrare più pezzi dello stesso articolo (quantita):
 *   vendite.numero cresce di quella quantità e la giacenza scala altrettanto,
 *   mentre vendite.importo resta il prezzo del singolo pezzo;
 * - merci.esistente decrementa per vendita, ma solo finché resta > 0:
 *   con giacenza già a zero o negativa la vendita viene comunque registrata
 *   (il pezzo è fisicamente sullo scaffale, è l'inventario a essere
 *   sbagliato) e la risposta la segnala con giacenza_esaurita;
 * - una vendita generata da QR con codice_EAN assente/mal formato non viene
 *   scritta finché l'operatore non conferma un EAN valido (vedi
 *   fixEanAndSell).
 */
final class SaleService
{
    private const MAX_CODICE_LENGTH = 13; // vendite.codice è varchar(13), più corto di merci.codice_merce varchar(15)

    /** Condiviso con INVENTARIO: vedi App\Service\EanAssigner. */
    private readonly EanAssigner $ean;

    /**
     * @param \Closure(): \PDO $connectionFactory Stessa istanza PDO
     *        condivisa (memoizzata a monte) con MerciRepository e
     *        VenditaRepository: la transazione deve coprire le scritture di
     *        entrambi i repository.
     */
    public function __construct(
        private readonly MerciRepositoryInterface $merci,
        private readonly VenditaRepositoryInterface $vendite,
        private readonly \Closure $connectionFactory,
        ?EanAssigner $ean = null,
    ) {
        $this->ean = $ean ?? new EanAssigner($merci);
    }

    /**
     * @param array{type: 'ean', code: string, quantita: int}|array{type: 'qr', fornitore: string, merce: string, quantita: int} $input
     * @return array<string, mixed>
     */
    public function registerSale(array $input): array
    {
        $product = $input['type'] === 'ean'
            ? $this->merci->findByEan($input['code'])
            : $this->merci->findByFornitoreMerce($input['fornitore'], $input['merce']);

        $this->guardCodeLength($product['codice_merce']);

        if ($input['type'] === 'qr' && !$this->ean->isValid($product['codice_ean'])) {
            return [
                'action' => 'ean_required',
                'product' => ProductPayload::da($product),
            ];
        }

        return $this->executeSale($product, $input['quantita']);
    }

    public function fixEanAndSell(string $fornitore, string $merce, string $ean, int $quantita): array
    {
        $product = $this->merci->findByFornitoreMerce($fornitore, $merce);

        $this->guardCodeLength($product['codice_merce']);

        $this->ean->guardAssegnabile($product['codice_ean'], $ean);

        return $this->executeSale($product, $quantita, $ean);
    }

    /**
     * @param array{codice_fornitore: string, codice_merce: string, descrizione: string, prezzo_di_vendita: int, codice_ean: ?string, esistente: ?int} $product
     */
    private function executeSale(array $product, int $quantita, ?string $newEan = null): array
    {
        $fornitore = $product['codice_fornitore'];
        $codice = $product['codice_merce'];
        $eanPrecedente = $product['codice_ean'];

        $connection = ($this->connectionFactory)();

        $this->vendite->acquireDailyLock($fornitore, $codice);

        try {
            $connection->beginTransaction();

            if ($newEan !== null) {
                $this->ean->assegna($fornitore, $codice, $newEan);
            }

            // La vendita è un fatto già avvenuto alla cassa: una giacenza
            // incoerente non deve impedirne la registrazione, viene solo
            // segnalata all'operatore. Il decremento resta però vincolato a
            // esistente > 0, per non spingere l'inventario del gestionale in
            // negativo per conto suo.
            $esistenteAggiornato = $product['esistente'];
            $giacenzaEsaurita = false;

            // esistente NULL = giacenza non tracciata per quell'articolo:
            // niente da decrementare e niente da segnalare.
            if ($product['esistente'] !== null) {
                if ($product['esistente'] <= 0) {
                    $giacenzaEsaurita = true;
                } elseif ($this->merci->decrementEsistente($fornitore, $codice, $quantita)) {
                    // Con meno pezzi a magazzino di quelli venduti la giacenza
                    // si ferma a zero: la vendita resta valida, ma lo scarto
                    // va segnalato come per la giacenza già esaurita.
                    $esistenteAggiornato = max(0, $product['esistente'] - $quantita);
                    $giacenzaEsaurita = $product['esistente'] < $quantita;
                } else {
                    // Race condition: un'altra vendita concorrente ha azzerato
                    // la giacenza tra la lettura iniziale e questo punto della
                    // transazione. Il valore letto non è più attendibile e non
                    // viene riportato come se lo fosse.
                    $giacenzaEsaurita = true;
                    $esistenteAggiornato = null;
                }
            }

            $vendita = $this->vendite->upsertToday($fornitore, $codice, $product['prezzo_di_vendita'], $quantita);

            $connection->commit();
        } catch (\Throwable $e) {
            if ($connection->inTransaction()) {
                $connection->rollBack();
            }
            throw $e;
        } finally {
            $this->vendite->releaseDailyLock($fornitore, $codice);
        }

        $product['codice_ean'] = $newEan ?? $product['codice_ean'];
        $product['esistente'] = $esistenteAggiornato;

        $result = [
            'action' => 'sale_registered',
            'product' => ProductPayload::da($product),
            'vendita' => [
                'quantita' => $quantita,
                'numero_oggi' => $vendita['numero'],
                'importo_unitario' => ProductPayload::euro($vendita['importo']),
                'esistente' => $esistenteAggiornato,
                'giacenza_esaurita' => $giacenzaEsaurita,
            ],
        ];

        if ($newEan !== null) {
            // Solo per l'audit trail: il valore precedente non è recuperabile
            // dal DB una volta sovrascritto (vedi VenditaController).
            $result['ean_precedente'] = $eanPrecedente;
        }

        return $result;
    }

    private function guardCodeLength(string $codiceMerce): void
    {
        if (strlen($codiceMerce) > self::MAX_CODICE_LENGTH) {
            throw new CodeTooLongException();
        }
    }
}
