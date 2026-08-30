<?php

declare(strict_types=1);

namespace App\Controller;

use App\Auth\SessionManager;
use App\Exception\CodeTooLongException;
use App\Exception\DatabaseUnavailableException;
use App\Exception\EanAlreadyAssignedException;
use App\Exception\EanAlreadySetException;
use App\Exception\LockTimeoutException;
use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;
use App\Exception\RequestInProgressException;
use App\Exception\UnauthorizedException;
use App\Exception\ValidationException;
use App\Http\Request;
use App\Http\Response;
use App\Logging\Logger;
use App\Service\IdempotencyStore;
use App\Service\SaleService;
use App\Validation\EanRequestValidator;
use App\Validation\IdempotencyKeyValidator;
use App\Validation\ScanRequestValidator;

final class VenditaController
{
    public function __construct(
        private readonly SaleService $saleService,
        private readonly SessionManager $session,
        private readonly IdempotencyStore $idempotency,
        private readonly Logger $logger,
        private readonly ScanRequestValidator $scanValidator = new ScanRequestValidator(),
        private readonly EanRequestValidator $eanValidator = new EanRequestValidator(),
        private readonly IdempotencyKeyValidator $keyValidator = new IdempotencyKeyValidator(),
    ) {
    }

    public function scan(Request $request): Response
    {
        try {
            $user = $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        try {
            $input = $this->scanValidator->validate($request);
            $key = $this->keyValidator->validate($request);
        } catch (ValidationException $e) {
            return $this->rifiuta($e, $user, 'vendita', [
                'type' => $request->input('type'),
                'code' => $request->input('code'),
                'fornitore' => $request->input('fornitore'),
                'merce' => $request->input('merce'),
                'quantita' => $request->input('quantita'),
            ]);
        }

        return $this->execute(
            $key,
            $user,
            'vendita',
            $input,
            fn (): array => $this->saleService->registerSale($input)
        );
    }

    public function fixEan(Request $request): Response
    {
        try {
            $user = $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        try {
            $input = $this->eanValidator->validate($request);
            $key = $this->keyValidator->validate($request);
        } catch (ValidationException $e) {
            return $this->rifiuta($e, $user, 'vendita/ean', [
                'fornitore' => $request->input('fornitore'),
                'merce' => $request->input('merce'),
                'ean' => $request->input('ean'),
                'quantita' => $request->input('quantita'),
            ]);
        }

        return $this->execute(
            $key,
            $user,
            'vendita/ean',
            $input,
            fn (): array => $this->saleService->fixEanAndSell(
                $input['fornitore'],
                $input['merce'],
                $input['ean'],
                $input['quantita']
            )
        );
    }

    /**
     * Input rifiutato dalla validazione. Viene registrato con i valori
     * ricevuti: senza questa traccia un "Parametri non validi" in negozio è
     * indiagnosticabile, perché il log non conserva nulla di ciò che il QR
     * conteneva davvero.
     *
     * @param array{id: int, email: string, nome: ?string} $user
     * @param array<string, mixed> $ricevuto
     */
    private function rifiuta(ValidationException $e, array $user, string $endpoint, array $ricevuto): Response
    {
        $this->logger->warning('Input rifiutato: ' . $e->getMessage(), [
            'email' => $user['email'],
            'endpoint' => $endpoint,
            'ricevuto' => array_map(
                static fn (mixed $v): mixed => is_string($v) ? mb_substr($v, 0, 64) : $v,
                array_filter($ricevuto, static fn (mixed $v): bool => $v !== null)
            ),
        ]);

        return Response::invalidInput($e->getMessage());
    }

    /**
     * Esegue l'operazione una sola volta per chiave di idempotenza, mappa le
     * eccezioni applicative sulle risposte e registra l'audit trail.
     *
     * @param array{id: int, email: string, nome: ?string} $user
     * @param array<string, mixed> $input Input già validato, registrato nel
     *        log quando l'articolo non viene trovato: senza, un "Nessun
     *        articolo trovato" in negozio non lascia alcuna traccia di quale
     *        codice sia stato letto (vedi anche rifiuta()).
     * @param \Closure(): array<string, mixed> $operation
     */
    private function execute(?string $key, array $user, string $endpoint, array $input, \Closure $operation): Response
    {
        if ($key === null) {
            // Traccia i client non ancora aggiornati: quando questa riga
            // smette di comparire nel log, la chiave può diventare
            // obbligatoria (vedi IdempotencyKeyValidator).
            $this->logger->warning('Scrittura senza chiave di idempotenza: client non aggiornato', [
                'email' => $user['email'],
                'endpoint' => $endpoint,
            ]);
        }

        if ($key !== null) {
            try {
                $precedente = $this->idempotency->reserve($key, $user['id'], $endpoint);
            } catch (RequestInProgressException) {
                $this->logger->warning('Richiesta ripetuta mentre la precedente è ancora in corso', [
                    'email' => $user['email'],
                    'endpoint' => $endpoint,
                    'chiave' => $key,
                ]);

                return Response::requestInProgress();
            }

            if ($precedente !== null) {
                $this->logger->info('Richiesta ripetuta: restituito l\'esito originale senza riscrivere', [
                    'email' => $user['email'],
                    'endpoint' => $endpoint,
                    'chiave' => $key,
                ]);

                return $this->toResponse($precedente);
            }
        }

        try {
            $result = $operation();
        } catch (ProductNotFoundException) {
            $this->logger->warning('Articolo non trovato in anagrafica', [
                'email' => $user['email'],
                'endpoint' => $endpoint,
                'ricevuto' => $input,
            ]);

            return $this->fail($key, Response::notFound());
        } catch (MultipleProductsException) {
            $this->logger->warning('Più articoli con lo stesso codice', [
                'email' => $user['email'],
                'endpoint' => $endpoint,
                'ricevuto' => $input,
            ]);

            return $this->fail($key, Response::multipleProducts());
        } catch (EanAlreadyAssignedException) {
            return $this->fail($key, Response::eanAlreadyAssigned());
        } catch (EanAlreadySetException) {
            $this->logger->warning('Tentata modifica di un EAN già valorizzato', [
                'email' => $user['email'],
                'endpoint' => $endpoint,
            ]);

            return $this->fail($key, Response::eanAlreadySet());
        } catch (CodeTooLongException) {
            return $this->fail($key, Response::codeTooLong());
        } catch (LockTimeoutException) {
            // Nessuna scrittura: un altro operatore sta registrando lo stesso
            // articolo. La chiave torna libera, il retry è legittimo.
            return $this->fail($key, Response::busy());
        } catch (DatabaseUnavailableException $e) {
            // Fallimento in fase di connessione: nulla è stato scritto, quindi
            // la chiave torna disponibile e l'operatore può ripetere la stessa
            // scansione appena il gestionale risponde. Un errore PDO
            // successivo (transazione già avviata) resta invece non gestito
            // qui e lascia la chiave prenotata: stato incerto, meglio un 409
            // che una vendita doppia.
            $this->logger->error($e->getMessage(), [
                'exception' => $e::class,
                'caused_by' => $e->getPrevious()?->getMessage(),
            ]);

            return $this->fail($key, Response::databaseUnavailable());
        }

        $this->audit($user, $endpoint, $result);

        if ($key !== null) {
            $this->idempotency->complete($key, $result);
        }

        return $this->toResponse($result);
    }

    /**
     * Errore applicativo noto: nulla è stato scritto sul DB legacy (le
     * eccezioni gestite qui vengono sollevate prima del commit o con
     * rollback), quindi la chiave torna disponibile e l'operatore può
     * ritentare la stessa scansione dopo aver risolto il problema.
     */
    private function fail(?string $key, Response $response): Response
    {
        if ($key !== null) {
            $this->idempotency->release($key);
        }

        return $response;
    }

    /**
     * @param array{id: int, email: string, nome: ?string} $user
     * @param array<string, mixed> $result
     */
    private function audit(array $user, string $endpoint, array $result): void
    {
        if ($result['action'] !== 'sale_registered') {
            return;
        }

        if (array_key_exists('ean_precedente', $result)) {
            // Con il valore precedente: una volta sovrascritto in "merci" non
            // è più recuperabile da nessuna parte.
            $this->logger->info('Codice EAN aggiornato in anagrafica', [
                'email' => $user['email'],
                'fornitore' => $result['product']['fornitore'],
                'merce' => $result['product']['merce'],
                'ean_precedente' => $result['ean_precedente'],
                'ean_nuovo' => $result['product']['codice_ean'],
            ]);
        }

        $this->logger->info('Vendita registrata', [
            'email' => $user['email'],
            'endpoint' => $endpoint,
            'fornitore' => $result['product']['fornitore'],
            'merce' => $result['product']['merce'],
            'quantita' => $result['vendita']['quantita'],
            'numero_oggi' => $result['vendita']['numero_oggi'],
            'importo_unitario' => $result['vendita']['importo_unitario'],
            'esistente' => $result['vendita']['esistente'],
            // Traccia le vendite registrate su giacenza già esaurita: sono
            // esattamente le righe di inventario da correggere nel gestionale.
            'giacenza_esaurita' => $result['vendita']['giacenza_esaurita'],
        ]);
    }

    /**
     * @param array<string, mixed> $result
     */
    private function toResponse(array $result): Response
    {
        if ($result['action'] === 'ean_required') {
            return Response::eanRequired($result['product']);
        }

        return Response::saleRegistered($result['product'], $result['vendita']);
    }
}
