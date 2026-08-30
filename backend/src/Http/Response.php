<?php

declare(strict_types=1);

namespace App\Http;

final class Response
{
    /**
     * @param array<string, mixed> $payload
     * @param string|null $rawBody Corpo non-JSON (il download di un file di
     *        inventario). Quando è valorizzato, $payload viene ignorato.
     * @param array<string, string> $headers
     */
    private function __construct(
        private readonly int $status,
        private readonly array $payload,
        private readonly ?string $rawBody = null,
        private readonly array $headers = [],
    ) {
    }

    /**
     * @param array<string, mixed> $product
     */
    public static function saleRegistered(array $product, array $vendita): self
    {
        return new self(200, [
            'success' => true,
            'action' => 'sale_registered',
            'product' => $product,
            'vendita' => $vendita,
        ]);
    }

    /**
     * @param array<string, mixed> $product
     */
    public static function eanRequired(array $product): self
    {
        return new self(200, [
            'success' => true,
            'action' => 'ean_required',
            'product' => $product,
        ]);
    }

    /**
     * Scheda articolo di PRODOTTO. La chiave "message" vuota fa parte del
     * contratto storico dell'endpoint /api/product: il frontend la legge, e
     * toglierla per pulizia romperebbe le PWA già installate sui telefoni
     * finché non aggiornano il Service Worker.
     *
     * @param array<string, mixed> $product
     */
    public static function productCard(array $product): self
    {
        return new self(200, [
            'success' => true,
            'message' => '',
            'product' => $product,
        ]);
    }

    /**
     * @param array<string, mixed> $product
     */
    public static function countRegistered(array $product, array $conteggio): self
    {
        return new self(200, [
            'success' => true,
            'action' => 'count_registered',
            'product' => $product,
            'conteggio' => $conteggio,
        ]);
    }

    /**
     * @param list<array{nome: string, righe: int, pezzi: int, aggiornato_il: string}> $files
     */
    public static function inventarioFiles(array $files, ?string $attivo): self
    {
        return new self(200, [
            'success' => true,
            'files' => $files,
            'attivo' => $attivo,
        ]);
    }

    /**
     * @param array{righe: int, pezzi: int} $riepilogo
     */
    public static function inventarioFileAttivo(string $nome, array $riepilogo): self
    {
        return new self(200, [
            'success' => true,
            'attivo' => $nome,
            'riepilogo' => $riepilogo,
        ]);
    }

    /**
     * Scaricamento di un file di inventario.
     *
     * text/plain e non text/tab-separated-values: il file va aperto tanto in
     * un foglio di calcolo quanto in un editor qualsiasi, e su Android un
     * content-type esotico porta il browser a non offrire nessuna
     * applicazione con cui aprirlo.
     *
     * Il nome del file viene dalla whitelist di NomeFileValidator (lettere,
     * cifre, trattino, underscore): non può contenere né virgolette né
     * a-capo, quindi non può alterare l'header Content-Disposition.
     */
    public static function download(string $filename, string $content): self
    {
        return new self(200, [], $content, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string) strlen($content),
        ]);
    }

    /**
     * @param array<string, mixed> $user
     */
    public static function authOk(array $user): self
    {
        return new self(200, [
            'success' => true,
            'user' => $user,
        ]);
    }

    public static function ok(): self
    {
        return new self(200, ['success' => true]);
    }

    public static function error(string $code, string $message, int $status): self
    {
        return new self($status, [
            'success' => false,
            'code' => $code,
            'message' => $message,
        ]);
    }

    /**
     * @param string|null $dettaglio Messaggio del validatore, già scritto per
     *        essere letto dall'operatore ("Codice EAN non valido", ...).
     *        Dire quale parametro è stato rifiutato evita di dover leggere i
     *        log per capire perché una scansione non passa.
     */
    public static function invalidInput(?string $dettaglio = null): self
    {
        return self::error('INVALID_INPUT', $dettaglio ?? 'Parametri non validi.', 400);
    }

    public static function unauthorized(): self
    {
        return self::error('UNAUTHORIZED', 'Accesso non autorizzato. Effettua il login.', 401);
    }

    public static function invalidCredentials(): self
    {
        return self::error('INVALID_CREDENTIALS', 'Credenziali non valide.', 401);
    }

    public static function notFound(): self
    {
        return self::error('PRODUCT_NOT_FOUND', 'Nessun articolo trovato.', 404);
    }

    public static function multipleProducts(): self
    {
        return self::error('MULTIPLE_PRODUCTS', 'Trovati più articoli.', 409);
    }

    public static function eanAlreadyAssigned(): self
    {
        return self::error('EAN_ALREADY_ASSIGNED', 'EAN già assegnato a un altro prodotto.', 409);
    }

    public static function eanAlreadySet(): self
    {
        return self::error(
            'EAN_ALREADY_SET',
            'Questo articolo ha già un codice EAN: la modifica va fatta dal gestionale.',
            409
        );
    }

    /**
     * vendite.codice è varchar(13), più corto di merci.codice_merce
     * varchar(15): meglio rifiutare che troncare silenziosamente il codice
     * di un articolo. Messaggio esplicito perché l'operatore capisca che il
     * problema è l'anagrafica e non la scansione.
     */
    public static function codeTooLong(): self
    {
        return self::error(
            'CODE_TOO_LONG',
            'Codice articolo troppo lungo per il registro vendite: registrare la vendita dal gestionale.',
            409
        );
    }

    public static function busy(): self
    {
        return self::error(
            'BUSY',
            'Articolo momentaneamente occupato da un\'altra registrazione. Riprova.',
            409
        );
    }

    public static function requestInProgress(): self
    {
        return self::error(
            'REQUEST_IN_PROGRESS',
            'Registrazione già in corso per questa scansione: controlla l\'esito prima di ripetere.',
            409
        );
    }

    public static function databaseUnavailable(): self
    {
        return self::error(
            'DB_UNAVAILABLE',
            'Gestionale non raggiungibile. Riprova tra qualche istante.',
            503
        );
    }

    public static function internalError(): self
    {
        return self::error('INTERNAL_ERROR', 'Errore interno.', 500);
    }

    public static function routeNotFound(): self
    {
        return self::error('NOT_FOUND', 'Risorsa non trovata.', 404);
    }

    public static function fileNotFound(): self
    {
        return self::error(
            'FILE_NOT_FOUND',
            'Il file di inventario non esiste più: selezionane o creane un altro.',
            404
        );
    }

    public static function fileAlreadyExists(): self
    {
        return self::error('FILE_EXISTS', 'Esiste già un file di inventario con questo nome.', 409);
    }

    public static function noFileSelected(): self
    {
        return self::error(
            'NO_FILE_SELECTED',
            'Nessun file di inventario selezionato: torna all\'elenco e scegline uno.',
            409
        );
    }

    /**
     * Scrittura sul file non riuscita: 503 e non 500, perché la causa
     * plausibile (disco pieno, volume non montato) è transitoria e il
     * messaggio deve dire all'operatore che quel pezzo NON è stato contato.
     */
    public static function writeFailed(): self
    {
        return self::error(
            'WRITE_FAILED',
            'Non è stato possibile scrivere sul file: il pezzo NON è stato contato. Riprova.',
            503
        );
    }

    public function send(): void
    {
        http_response_code($this->status);
        header('Cache-Control: no-store');

        if ($this->rawBody !== null) {
            foreach ($this->headers as $nome => $valore) {
                header($nome . ': ' . $valore);
            }

            echo $this->rawBody;

            return;
        }

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($this->payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
