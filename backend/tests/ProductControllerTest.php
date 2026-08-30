<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config\Config;
use App\Controller\ProductController;
use PHPUnit\Framework\TestCase;

/**
 * La scheda prodotto restituita al client: è l'unica cosa che questa
 * applicazione produce, e la costruisce a mano da una riga di JOIN con
 * parecchie colonne opzionali.
 */
final class ProductControllerTest extends TestCase
{
    private function config(): Config
    {
        putenv('IMG_BASE_URL=https://immagini.example.com/IMG/');

        // Percorso inesistente: Config ricade sull'ambiente di processo.
        return Config::fromEnvFile('/dev/null/inesistente');
    }

    private function controller(FakeProductRepository $repository): ProductController
    {
        return new ProductController($repository, $this->config());
    }

    public function testSchedaProdottoCompleta(): void
    {
        $repository = FakeProductRepository::conRiga();

        $response = $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '8001234567890'])
        );

        self::assertSame(200, ResponseInspector::stato($response));
        $product = ResponseInspector::payload($response)['product'];

        self::assertSame('DJE', $product['fornitore']);
        self::assertSame('Articolo di prova', $product['descr_breve']);
        self::assertSame('Djeco', $product['ditta']);
        self::assertSame('12,34', $product['prezzo_offline'], 'i prezzi in anagrafica sono in centesimi interi');
        self::assertSame('https://immagini.example.com/IMG/DJE/DJE00031.jpg', $product['immagine_url']);
        self::assertSame(5, $product['esistente']);
    }

    /**
     * file_immagine arriva da extmerci con una LEFT JOIN: l'articolo esiste
     * anche col solo record in merci. In quel caso non si deve comporre un
     * URL che punterebbe a un'immagine inesistente — il frontend mostra un
     * segnaposto.
     */
    public function testSenzaImmagineNonSiComponeUnUrl(): void
    {
        $repository = FakeProductRepository::conRiga(['file_immagine' => null]);

        $response = $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '8001234567890'])
        );
        $product = ResponseInspector::payload($response)['product'];

        self::assertNull($product['file_immagine']);
        self::assertNull($product['immagine_url']);
    }

    public function testGiacenzaNonTracciataRestaNulla(): void
    {
        $repository = FakeProductRepository::conRiga(['esistente' => null]);

        $response = $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '8001234567890'])
        );

        self::assertNull(ResponseInspector::payload($response)['product']['esistente']);
    }

    public function testPrezzoAZeroEFormattatoComeGliAltri(): void
    {
        $repository = FakeProductRepository::conRiga(['prezzo_di_vendita' => 0]);

        $response = $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '8001234567890'])
        );

        self::assertSame('0,00', ResponseInspector::payload($response)['product']['prezzo_offline']);
    }

    public function testLEanNormalizzatoArrivaAlRepository(): void
    {
        $repository = FakeProductRepository::conRiga();

        $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '087123456789'])
        );

        self::assertSame('0087123456789', $repository->eanCercato);
    }

    public function testQrInterrogaPerFornitoreEMerce(): void
    {
        $repository = FakeProductRepository::conRiga();

        $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'qr', 'fornitore' => 'DJE', 'merce' => '8723.PET'])
        );

        self::assertSame(['DJE', '8723.PET'], $repository->codiciCercati);
    }

    public function testArticoloInesistente(): void
    {
        $response = $this->controller(new FakeProductRepository(null))->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '8001234567890'])
        );

        self::assertSame(404, ResponseInspector::stato($response));
        self::assertSame('PRODUCT_NOT_FOUND', ResponseInspector::payload($response)['code']);
    }

    public function testCodiceAmbiguoNonSceglieUnArticoloACaso(): void
    {
        $response = $this->controller(new FakeProductRepository(null, ambiguo: true))->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => '8001234567890'])
        );

        self::assertSame(409, ResponseInspector::stato($response));
        self::assertSame('MULTIPLE_PRODUCTS', ResponseInspector::payload($response)['code']);
    }

    /**
     * Input rifiutato: il repository non deve nemmeno essere interrogato, cioè
     * nessuna connessione al gestionale viene aperta. È ciò che impedisce a
     * una raffica di richieste malformate — su un endpoint pubblico, la cosa
     * più facile da mandare — di trasformarsi in una raffica di connessioni.
     */
    public function testInputNonValidoNonToccaIlDatabase(): void
    {
        $repository = FakeProductRepository::conRiga();

        $response = $this->controller($repository)->handleProductLookup(
            TestRequest::conCorpo(['type' => 'ean', 'code' => 'non-un-ean'])
        );

        self::assertSame(400, ResponseInspector::stato($response));
        self::assertNull($repository->eanCercato);
        self::assertNull($repository->codiciCercati);
    }
}
