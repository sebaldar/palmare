<?php

declare(strict_types=1);

namespace App\Repository;

use App\Config\Config;
use App\Exception\MultipleProductsException;
use App\Exception\ProductNotFoundException;
use App\Validation\EanNormalizer;
use PDO;

final class ProductRepository implements ProductRepositoryInterface
{
    private ?PDO $connection = null;

    /**
     * @param \Closure(): PDO $connectionFactory Connessione creata pigramente:
     *        deve aprirsi solo alla prima query effettiva, dopo che l'input
     *        è già stato validato (vedi public/index.php), non ad ogni richiesta.
     */
    public function __construct(
        private readonly \Closure $connectionFactory,
        private readonly Config $config,
        private readonly EanNormalizer $ean = new EanNormalizer(),
    ) {
    }

    private function connection(): PDO
    {
        return $this->connection ??= ($this->connectionFactory)();
    }

    /**
     * @return array<string, mixed>
     */
    public function findByEan(string $ean): array
    {
        // Lo stesso codice a barre convive in anagrafica in due forme (UPC-A a
        // 12 cifre e la sua normalizzazione a 13, vedi EanNormalizer): si
        // cercano entrambe, invece di pretendere che i dati siano coerenti.
        $placeholders = [];
        $params = [];
        foreach ($this->ean->variants($ean) as $i => $variante) {
            $placeholders[] = ":ean{$i}";
            $params["ean{$i}"] = $variante;
        }

        return $this->fetchOne(
            $this->baseQuery() . ' WHERE M.codice_ean IN (' . implode(', ', $placeholders) . ')',
            $params
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function findByFornitoreMerce(string $fornitore, string $merce): array
    {
        return $this->fetchOne(
            $this->baseQuery() . ' WHERE M.codice_fornitore = :fornitore AND M.codice_merce = :merce',
            ['fornitore' => $fornitore, 'merce' => $merce]
        );
    }

    /**
     * @param array<string, int|string> $params
     * @return array<string, mixed>
     *
     * @throws ProductNotFoundException
     * @throws MultipleProductsException
     */
    private function fetchOne(string $sql, array $params): array
    {
        $statement = $this->connection()->prepare($sql);
        $statement->execute($params);
        $rows = $statement->fetchAll();

        if (count($rows) === 0) {
            throw new ProductNotFoundException();
        }

        if (count($rows) > 1) {
            throw new MultipleProductsException();
        }

        return $rows[0];
    }

    private function baseQuery(): string
    {
        $extMerci = $this->config->tableExtMerci();
        $merci = $this->config->tableMerci();
        $tipoMerce = $this->config->tableTipoMerce();
        $classificazione = $this->config->tableClassificazioneArticoli();
        $fornitori = $this->config->tableFornitori();
        $produttori = $this->config->tableProduttori();
        $materiali = $this->config->tableMateriali();
        $condizione = $this->config->tableCondizione();
        $aliquotaIva = $this->config->tableAliquotaIva();

        return <<<SQL
            SELECT
                M.codice_fornitore AS fornitore, M.codice_merce AS merce,
                COALESCE(NULLIF(TRIM(E.descrizione_adwords), ''), M.descrizione) AS descr_breve,
                E.file_immagine, M.fuori_produzione, M.codice_ean,
                M.prezzo_di_vendita, M.prezzo_di_vendita_web,
                A.aliquota_iva,
                M.esistente, E.descrizione AS descr_lunga, E.selezionato,
                E.da_anni, E.a_anni,
                E.campo, E.file_media, E.sesso, E.novita, E.promozione,
                COALESCE(CD.descrizione, '') AS condizione,
                E.prezzo_promozione,
                E.classificazione, C.descrizione AS descr_classificazione,
                E.categoria_merce, T.descrizione AS descr_categoria,
                P.meta_keywords, P.logo,
                COALESCE(P.nome, F.denominazione) AS ditta,
                COALESCE(MT.descrizione, '') AS materiale,
                COALESCE(E.dimensioni, '') AS dimensioni
            FROM {$merci} M
            LEFT JOIN {$extMerci} E ON E.fornitore = M.codice_fornitore AND E.merce = M.codice_merce
            LEFT JOIN {$tipoMerce} T ON E.categoria_merce = T.codice
            LEFT JOIN {$classificazione} C ON E.classificazione = C.codice
            LEFT JOIN {$fornitori} F ON M.codice_fornitore = F.codice
            LEFT JOIN {$produttori} P ON M.codice_fornitore = P.produttore
            LEFT JOIN {$materiali} MT ON E.materiale = MT.codice
            LEFT JOIN {$condizione} CD ON E.condizione = CD.condizione
            LEFT JOIN {$aliquotaIva} A ON M.codice_IVA = A.codice
            SQL;
    }
}
