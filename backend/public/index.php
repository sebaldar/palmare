<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Auth\AuthRepository;
use App\Auth\SessionManager;
use App\Config\Config;
use App\Controller\AuthController;
use App\Controller\InventarioController;
use App\Controller\ProductController;
use App\Controller\VenditaController;
use App\Database\AuthConnection;
use App\Database\Connection;
use App\Http\ErrorHandler;
use App\Http\Request;
use App\Http\Response;
use App\Logging\Logger;
use App\Repository\InventarioFileRepository;
use App\Repository\MerciRepository;
use App\Repository\ProductRepository;
use App\Repository\VenditaRepository;
use App\Service\IdempotencyStore;
use App\Service\InventarioService;
use App\Service\SaleService;

$config = Config::fromEnvFile(dirname(__DIR__) . '/.env');
date_default_timezone_set($config->timezone());

$logger = new Logger($config->logPath(), $config->logLevel());
ErrorHandler::register($logger);

$request = Request::fromGlobals();
$method = $request->method();
$path = $request->path();

try {
    // Connessioni create pigramente (solo al primo utilizzo effettivo, dopo
    // la validazione dell'input): un input non valido o una richiesta non
    // autenticata devono fallire senza mai aprire una connessione. La stessa
    // istanza PDO verso il DB legacy è condivisa tra MerciRepository,
    // VenditaRepository e SaleService, così l'upsert vendita e il decremento
    // giacenza avvengono nella stessa transazione.
    $legacyPdo = null;
    $legacyConnectionFactory = static function () use (&$legacyPdo, $config): \PDO {
        return $legacyPdo ??= Connection::fromConfig($config);
    };

    $authPdo = null;
    $authConnectionFactory = static function () use (&$authPdo, $config): \PDO {
        return $authPdo ??= AuthConnection::fromConfig($config);
    };

    $session = new SessionManager($config);

    $merciRepository = new MerciRepository($legacyConnectionFactory, $config);

    // ------------------------------------------------------------------
    // PRODOTTO: consultazione pubblica, e quindi un caso a sé.
    //
    // Esce di qui PRIMA che venga registrata qualunque rotta di
    // autenticazione. Non è un dettaglio d'ordine: questa applicazione non ha
    // operatori, è raggiungibile da chiunque su Internet, e non deve avere
    // nemmeno un /api/auth/login da bersagliare — né uno store di credenziali
    // da cui leggere. Il modo più solido di garantirlo è che quelle rotte non
    // esistano proprio, invece di proteggerle.
    // ------------------------------------------------------------------
    if ($config->appModule() === 'prodotto') {
        if ($method === 'POST' && $path === '/api/product') {
            $productRepository = new ProductRepository($legacyConnectionFactory, $config);
            (new ProductController($productRepository, $config))->handleProductLookup($request)->send();
            return;
        }

        Response::routeNotFound()->send();
        return;
    }

    // Costruiti solo da qui in poi: il modulo PRODOTTO è già uscito, e non
    // deve avere in mano nemmeno un riferimento allo store delle credenziali.
    $authRepository = new AuthRepository($authConnectionFactory);
    $idempotencyStore = new IdempotencyStore($authConnectionFactory);

    // Le rotte di autenticazione sono le stesse per le due applicazioni che
    // scrivono: stessa immagine, stesso store SQLite delle credenziali (volume
    // "auth_data" condiviso), stessi operatori.

    if ($method === 'POST' && $path === '/api/auth/login') {
        (new AuthController($authRepository, $session, $logger))->login($request)->send();
        return;
    }

    if ($method === 'POST' && $path === '/api/auth/logout') {
        (new AuthController($authRepository, $session, $logger))->logout()->send();
        return;
    }

    if ($method === 'GET' && $path === '/api/auth/me') {
        (new AuthController($authRepository, $session, $logger))->me()->send();
        return;
    }

    // Ogni backend espone SOLO le rotte della propria applicazione
    // (APP_MODULE nel .env, vedi App\Config\Config::appModule): l'immagine è
    // una sola, ma ciascun container ha credenziali MariaDB con un perimetro
    // diverso e montaggi diversi. Meglio un 404 netto che un guasto oscuro.
    if ($config->appModule() === 'inventario') {
        $inventarioFiles = new InventarioFileRepository($config->inventarioDataDir());
        $inventarioService = new InventarioService($merciRepository, $inventarioFiles, $legacyConnectionFactory);
        $inventario = static fn (): InventarioController => new InventarioController(
            $inventarioService,
            $inventarioFiles,
            $session,
            $idempotencyStore,
            $logger
        );

        if ($method === 'GET' && $path === '/api/inventario/file') {
            $inventario()->elenco()->send();
            return;
        }

        if ($method === 'POST' && $path === '/api/inventario/file') {
            $inventario()->seleziona($request)->send();
            return;
        }

        // Il nome arriva come segmento di URL ed è ancora percent-encoded:
        // "[^/]+" cattura quindi anche un "%2f", che rawurldecode trasforma in
        // una barra — e NomeFileValidator rifiuta. Nessun percorso viene
        // composto prima di quella validazione.
        if ($method === 'GET' && preg_match('#^/api/inventario/file/([^/]+)/download$#', $path, $match) === 1) {
            $inventario()->scarica(rawurldecode($match[1]))->send();
            return;
        }

        if ($method === 'POST' && $path === '/api/inventario/scan') {
            $inventario()->scan($request)->send();
            return;
        }

        if ($method === 'POST' && $path === '/api/inventario/scan/ean') {
            $inventario()->fixEan($request)->send();
            return;
        }

        Response::routeNotFound()->send();
        return;
    }

    $venditaRepository = new VenditaRepository($legacyConnectionFactory, $config, $logger);
    $saleService = new SaleService($merciRepository, $venditaRepository, $legacyConnectionFactory);

    if ($method === 'POST' && $path === '/api/vendita') {
        (new VenditaController($saleService, $session, $idempotencyStore, $logger))->scan($request)->send();
        return;
    }

    if ($method === 'POST' && $path === '/api/vendita/ean') {
        (new VenditaController($saleService, $session, $idempotencyStore, $logger))->fixEan($request)->send();
        return;
    }

    Response::routeNotFound()->send();
} catch (\App\Exception\DatabaseUnavailableException | \PDOException $e) {
    // DB legacy remoto irraggiungibile o in errore: è la causa più probabile
    // di un fallimento in produzione ed è un problema transitorio, non un
    // bug. Merita un messaggio che dica all'operatore di riprovare, invece
    // del generico "Errore interno".
    $logger->error($e->getMessage(), [
        'exception' => $e::class,
        'caused_by' => $e->getPrevious()?->getMessage(),
    ]);
    Response::databaseUnavailable()->send();
} catch (\Throwable $e) {
    $logger->error($e->getMessage(), [
        'exception' => $e::class,
        'caused_by' => $e->getPrevious()?->getMessage(),
    ]);
    Response::internalError()->send();
}
