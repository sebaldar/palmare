<?php

declare(strict_types=1);

namespace App\Service;

use App\Exception\EanAlreadyAssignedException;
use App\Exception\EanAlreadySetException;
use App\Repository\MerciRepositoryInterface;
use App\Validation\EanNormalizer;

/**
 * Assegnazione di un codice EAN mancante in anagrafica.
 *
 * È l'unica scrittura che entrambe le applicazioni fanno sul DB legacy
 * (VENDITE la fa insieme alla vendita, INVENTARIO insieme al conteggio), e
 * la parte delicata è la stessa in tutti e due i casi: senza il controllo di
 * unicità **dentro** la transazione due operatori possono assegnare lo stesso
 * EAN a due articoli diversi nello stesso istante, e da quel momento ogni
 * scansione di quel codice diventa ambigua (MultipleProductsException) senza
 * che l'anagrafica dica più quale delle due assegnazioni fosse quella buona.
 *
 * Vive in una classe sola perché quella logica non deve poter divergere fra
 * le due app.
 */
final class EanAssigner
{
    public function __construct(
        private readonly MerciRepositoryInterface $merci,
        private readonly EanNormalizer $ean = new EanNormalizer(),
    ) {
    }

    /**
     * Un UPC-A a 12 cifre in anagrafica è un codice valido a tutti gli
     * effetti: chiederne la "correzione" all'operatore lo porterebbe a
     * sovrascrivere un dato buono (1.420 articoli).
     */
    public function isValid(?string $ean): bool
    {
        return $this->ean->isValid($ean);
    }

    /**
     * Da chiamare PRIMA di aprire la transazione.
     *
     * L'app colma un dato mancante, non riscrive l'anagrafica del gestionale.
     * Senza questo controllo lato servizio il vincolo vivrebbe solo nella UI
     * (il pulsante compare solo dopo un "ean_required"), e una chiamata
     * diretta all'endpoint — o un doppio invio con parametri stantii —
     * potrebbe sovrascrivere l'EAN di un articolo qualsiasi, senza che il
     * valore precedente resti da nessuna parte.
     *
     * @throws EanAlreadySetException
     */
    public function guardAssegnabile(?string $eanInAnagrafica, string $nuovo): void
    {
        if ($this->isValid($eanInAnagrafica) && $eanInAnagrafica !== $nuovo) {
            throw new EanAlreadySetException();
        }
    }

    /**
     * Da chiamare DENTRO la transazione: fuori, il controllo di unicità
     * sarebbe un TOCTOU.
     *
     * @throws EanAlreadyAssignedException
     */
    public function assegna(string $fornitore, string $merce, string $ean): void
    {
        if ($this->merci->isEanAssignedToOther($ean, $fornitore, $merce)) {
            throw new EanAlreadyAssignedException();
        }

        $this->merci->updateEan($fornitore, $merce, $ean);
    }
}
