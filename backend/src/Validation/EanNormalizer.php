<?php

declare(strict_types=1);

namespace App\Validation;

/**
 * Codici a barre a 8, 12 o 13 cifre.
 *
 * Le 12 cifre sono un **UPC-A**, il formato americano: la sua forma EAN-13 è
 * lo stesso codice con uno zero davanti, corrispondenza esatta e non
 * un'euristica. I lettori — sia la BarcodeDetector nativa sia il decoder
 * JavaScript — restituiscono un UPC-A in 12 cifre, mentre l'anagrafica lo
 * memorizza quasi sempre normalizzato a 13: senza questa conversione l'app
 * scarta la scansione prima ancora di interrogare il gestionale.
 *
 * Misurato sull'anagrafica il 12 agosto 2026: 5.109 articoli hanno un EAN-13
 * che inizia per zero (UPC-A normalizzati) e altri 1.420 lo conservano a 12
 * cifre. Poiché le due forme convivono, la ricerca prova entrambe (vedi
 * variants) invece di pretendere che i dati siano coerenti.
 *
 * Gli 8 cifre restano intoccati di proposito: un lettore restituisce in 8
 * cifre anche gli UPC-E, che però si sovrappongono agli EAN-8 legittimi (61
 * articoli). Espanderli richiederebbe di sapere quale formato è stato letto:
 * indovinare significherebbe vendere l'articolo sbagliato.
 */
final class EanNormalizer
{
    private const PATTERN = '/^(\d{8}|\d{12}|\d{13})$/';

    /**
     * @return string|null Forma canonica (UPC-A portato a 13 cifre), null se
     *         il valore non è un codice a barre utilizzabile
     */
    public function normalize(mixed $value): ?string
    {
        if (!is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            return null;
        }

        return strlen($value) === 12 ? '0' . $value : $value;
    }

    public function isValid(?string $ean): bool
    {
        return $ean !== null && preg_match(self::PATTERN, $ean) === 1;
    }

    /**
     * Forme sotto cui lo stesso codice può essere memorizzato in anagrafica.
     *
     * @return list<string>
     */
    public function variants(string $ean): array
    {
        if (strlen($ean) === 13 && $ean[0] === '0') {
            return [$ean, substr($ean, 1)];
        }

        if (strlen($ean) === 12) {
            return ['0' . $ean, $ean];
        }

        return [$ean];
    }
}
