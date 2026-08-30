<?php

declare(strict_types=1);

namespace App\Controller;

use App\Auth\SessionManager;
use App\Exception\DatabaseUnavailableException;
use App\Exception\EanAlreadyAssignedException;
use App\Exception\EanAlreadySetException;
use App\Exception\InventarioFileExistsException;
use App\Exception\InventarioFileNotFoundException;
use App\Exception\InventarioWriteException;
use App\Exception\MultipleProductsException;
use App\Exception\NoInventarioFileException;
use App\Exception\ProductNotFoundException;
use App\Exception\RequestInProgressException;
use App\Exception\UnauthorizedException;
use App\Exception\ValidationException;
use App\Http\Request;
use App\Http\Response;
use App\Logging\Logger;
use App\Repository\InventarioFileRepositoryInterface;
use App\Service\IdempotencyStore;
use App\Service\InventarioService;
use App\Validation\EanRequestValidator;
use App\Validation\IdempotencyKeyValidator;
use App\Validation\NomeFileValidator;
use App\Validation\QuantitaNormalizer;
use App\Validation\ScanRequestValidator;

/**
 * Rotte di INVENTARIO. Struttura volutamente parallela a VenditaController
 * (autenticazione, validazione, idempotenza, audit): chi ha in mano uno dei
 * due file ritrova nell'altro lo stesso ordine.
 *
 * Il file di lavoro sta in sessione e non nel corpo di ogni richiesta:
 * riaprendo l'app a metà inventario si riprende da dove si era rimasti,
 * invece di dover ricordare su quale file si stava contando. Il prezzo è che
 * una scansione arrivata dopo la scadenza della sessione va rifiutata con un
 * messaggio comprensibile, invece di finire nel file sbagliato.
 */
final class InventarioController
{
    private const CHIAVE_SESSIONE = 'inventario_file';

    private readonly ScanRequestValidator $scanValidator;
    private readonly EanRequestValidator $eanValidator;

    public function __construct(
        private readonly InventarioService $inventario,
        private readonly InventarioFileRepositoryInterface $file,
        private readonly SessionManager $session,
        private readonly IdempotencyStore $idempotency,
        private readonly Logger $logger,
        private readonly NomeFileValidator $nomi = new NomeFileValidator(),
        private readonly IdempotencyKeyValidator $keyValidator = new IdempotencyKeyValidator(),
    ) {
        // Stessi validatori di VENDITE, con l'unica differenza che qui conta:
        // le quantità negative sono ammesse, perché sono il modo in cui si
        // corregge un pezzo contato di troppo (vedi QuantitaNormalizer).
        $quantita = new QuantitaNormalizer(consentiNegativi: true);
        $this->scanValidator = new ScanRequestValidator(quantita: $quantita);
        $this->eanValidator = new EanRequestValidator(quantita: $quantita);
    }

    public function elenco(): Response
    {
        try {
            $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        $attivo = $this->session->ricordato(self::CHIAVE_SESSIONE);

        // Il file ricordato può essere stato cancellato dall'host nel
        // frattempo: si dimentica invece di proporlo come attivo.
        if ($attivo !== null && !$this->file->esiste($attivo)) {
            $this->session->dimentica(self::CHIAVE_SESSIONE);
            $attivo = null;
        }

        return Response::inventarioFiles($this->file->elenco(), $attivo);
    }

    /**
     * Sceglie il file su cui contare, creandolo se richiesto.
     */
    public function seleziona(Request $request): Response
    {
        try {
            $user = $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        try {
            $nome = $this->nomi->validate($request->input('nome'));
        } catch (ValidationException $e) {
            return Response::invalidInput($e->getMessage());
        }

        $crea = $request->input('crea') === true;

        try {
            if ($crea) {
                $this->file->crea($nome);
                $this->logger->info('Nuovo file di inventario', [
                    'email' => $user['email'],
                    'file' => $nome,
                ]);
            } elseif (!$this->file->esiste($nome)) {
                return Response::fileNotFound();
            }

            $riepilogo = $this->file->riepilogo($nome);
        } catch (InventarioFileExistsException) {
            return Response::fileAlreadyExists();
        } catch (InventarioFileNotFoundException) {
            return Response::fileNotFound();
        } catch (InventarioWriteException $e) {
            $this->logger->error($e->getMessage(), ['email' => $user['email'], 'file' => $nome]);

            return Response::writeFailed();
        }

        $this->session->ricorda(self::CHIAVE_SESSIONE, $nome);

        return Response::inventarioFileAttivo($nome, $riepilogo);
    }

    /**
     * @param string $nome Segmento di URL già decodificato, ma NON ancora
     *        validato: passa da NomeFileValidator prima di toccare qualunque
     *        percorso sul filesystem.
     */
    public function scarica(string $nome): Response
    {
        try {
            $user = $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        try {
            $nome = $this->nomi->validate($nome);
            $contenuto = $this->file->contenuto($nome);
        } catch (ValidationException) {
            // Nome fuori dalla whitelist: non è una richiesta legittima
            // dell'app. Risposta identica a "file inesistente", per non
            // confermare a un curioso che la validazione è il muro che ha
            // incontrato.
            $this->logger->warning('Richiesta di download con nome file non valido', [
                'email' => $user['email'],
                'ricevuto' => mb_substr($nome, 0, 64),
            ]);

            return Response::fileNotFound();
        } catch (InventarioFileNotFoundException) {
            return Response::fileNotFound();
        }

        $this->logger->info('File di inventario scaricato', [
            'email' => $user['email'],
            'file' => $nome,
            'byte' => strlen($contenuto),
        ]);

        return Response::download($nome . '.txt', $contenuto);
    }

    public function scan(Request $request): Response
    {
        try {
            $user = $this->session->requireUser();
        } catch (UnauthorizedException) {
            return Response::unauthorized();
        }

        try {
            $nomeFile = $this->fileAttivo();
            $input = $this->scanValidator->validate($request);
            $key = $this->keyValidator->validate($request);
        } catch (NoInventarioFileException) {
            return Response::noFileSelected();
        } catch (ValidationException $e) {
            return $this->rifiuta($e, $user, 'inventario', [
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
            'inventario',
            $input + ['file' => $nomeFile],
            fn (): array => $this->inventario->conta($input, $nomeFile)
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
            $nomeFile = $this->fileAttivo();
            $input = $this->eanValidator->validate($request);
            $key = $this->keyValidator->validate($request);
        } catch (NoInventarioFileException) {
            return Response::noFileSelected();
        } catch (ValidationException $e) {
            return $this->rifiuta($e, $user, 'inventario/ean', [
                'fornitore' => $request->input('fornitore'),
                'merce' => $request->input('merce'),
                'ean' => $request->input('ean'),
                'quantita' => $request->input('quantita'),
            ]);
        }

        return $this->execute(
            $key,
            $user,
            'inventario/ean',
            $input + ['file' => $nomeFile],
            fn (): array => $this->inventario->fixEanAndCount(
                $input['fornitore'],
                $input['merce'],
                $input['ean'],
                $input['quantita'],
                $nomeFile
            )
        );
    }

    /**
     * @throws NoInventarioFileException
     */
    private function fileAttivo(): string
    {
        $nome = $this->session->ricordato(self::CHIAVE_SESSIONE);

        if ($nome === null || !$this->file->esiste($nome)) {
            throw new NoInventarioFileException();
        }

        return $nome;
    }

    /**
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
     * @param array{id: int, email: string, nome: ?string} $user
     * @param array<string, mixed> $input
     * @param \Closure(): array<string, mixed> $operation
     */
    private function execute(?string $key, array $user, string $endpoint, array $input, \Closure $operation): Response
    {
        if ($key === null) {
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
        } catch (InventarioFileNotFoundException) {
            // Il file è sparito fra la selezione e la scansione: la sessione
            // non deve continuare a puntarci, o ogni scansione successiva
            // ripeterebbe lo stesso errore.
            $this->session->dimentica(self::CHIAVE_SESSIONE);

            return $this->fail($key, Response::fileNotFound());
        } catch (InventarioWriteException $e) {
            // Se l'EAN era da assegnare, a questo punto è già stato scritto in
            // anagrafica (il commit precede la scrittura del file, per
            // costruzione): riprovare la stessa scansione è sicuro, la seconda
            // volta l'articolo ha già il suo EAN e si limita a contare.
            $this->logger->error($e->getMessage(), [
                'email' => $user['email'],
                'endpoint' => $endpoint,
                'ricevuto' => $input,
            ]);

            return $this->fail($key, Response::writeFailed());
        } catch (DatabaseUnavailableException $e) {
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

    private function fail(?string $key, Response $response): Response
    {
        if ($key !== null) {
            $this->idempotency->release($key);
        }

        return $response;
    }

    /**
     * L'audit trail dell'inventario vive QUI e non nel file: il file contiene
     * due colonne (EAN e numero) e non dice né chi ha contato né quando. Con
     * LOG_LEVEL=info queste righe sono l'unico posto in cui, a distanza di
     * settimane, si può risalire a chi ha scritto una certa riga.
     *
     * @param array{id: int, email: string, nome: ?string} $user
     * @param array<string, mixed> $result
     */
    private function audit(array $user, string $endpoint, array $result): void
    {
        if ($result['action'] !== 'count_registered') {
            return;
        }

        if (array_key_exists('ean_precedente', $result)) {
            $this->logger->info('Codice EAN aggiornato in anagrafica', [
                'email' => $user['email'],
                'fornitore' => $result['product']['fornitore'],
                'merce' => $result['product']['merce'],
                'ean_precedente' => $result['ean_precedente'],
                'ean_nuovo' => $result['product']['codice_ean'],
            ]);
        }

        $this->logger->info('Conteggio inventario', [
            'email' => $user['email'],
            'endpoint' => $endpoint,
            'file' => $result['conteggio']['file'],
            'ean' => $result['product']['codice_ean'],
            'fornitore' => $result['product']['fornitore'],
            'merce' => $result['product']['merce'],
            'quantita' => $result['conteggio']['quantita'],
            'totale_articolo' => $result['conteggio']['totale_articolo'],
            // La giacenza secondo il gestionale al momento del conteggio: è
            // il termine di paragone che il file, con due sole colonne, non
            // conserva.
            'esistente_gestionale' => $result['product']['esistente'],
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

        return Response::countRegistered($result['product'], $result['conteggio']);
    }
}
