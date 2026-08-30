<?php

declare(strict_types=1);

namespace App\Repository;

use App\Exception\InventarioFileExistsException;
use App\Exception\InventarioFileNotFoundException;
use App\Exception\InventarioWriteException;
use App\Validation\NomeFileValidator;

/**
 * I file di inventario, su un bind mount dell'host (INVENTARIO_DATA_DIR).
 *
 * Formato di una riga: <codice_EAN><TAB><numero><CRLF>
 *
 * Una riga per ogni scansione, non per ogni articolo: lo stesso EAN può
 * comparire più volte e il file ricalca la sequenza reale delle scansioni.
 * Una correzione (un pezzo contato di troppo) è una riga con numero negativo,
 * non la cancellazione di una riga precedente: così il file resta in sola
 * aggiunta e non perde la traccia di ciò che è successo davvero.
 *
 * In scrittura il separatore è sempre un TAB vero e il fine riga sempre CRLF.
 * In lettura si accetta anche una sequenza qualsiasi di spazi al posto del TAB
 * e il fine riga LF: il TAB è invisibile e un file riaperto in un editor
 * — su Windows come su Linux — torna facilmente indietro con l'uno o l'altro
 * sostituito, e i conteggi mostrati all'operatore non devono rompersi per
 * questo.
 *
 * Concorrenza: ogni scrittura è una sola fwrite() sotto flock(LOCK_EX), in
 * append. Non c'è read-modify-write dell'intero file, quindi due operatori
 * sullo stesso file non possono sovrascriversi a vicenda e un'interruzione
 * non può danneggiare le righe già scritte.
 */
final class InventarioFileRepository implements InventarioFileRepositoryInterface
{
    private const SUFFISSO = '.txt';
    private const SEPARATORE = "\t";
    private const FINE_RIGA = "\r\n";

    public function __construct(
        private readonly string $directory,
        private readonly NomeFileValidator $nomi = new NomeFileValidator(),
    ) {
    }

    /**
     * @return list<array{nome: string, righe: int, pezzi: int, aggiornato_il: string}>
     */
    public function elenco(): array
    {
        $percorsi = glob($this->directory . '/*' . self::SUFFISSO);

        if ($percorsi === false) {
            return [];
        }

        $files = [];

        foreach ($percorsi as $percorso) {
            $nome = basename($percorso, self::SUFFISSO);

            // Un file con un nome fuori dalla whitelist non è stato creato
            // dall'app: non lo si espone, perché il client non potrebbe
            // comunque rimandarlo indietro senza essere rifiutato.
            if (!$this->nomi->isValido($nome) || !is_file($percorso)) {
                continue;
            }

            $contenuto = @file_get_contents($percorso);
            $conteggi = $this->conta($contenuto === false ? '' : $contenuto);

            $files[] = [
                'nome' => $nome,
                'righe' => $conteggi['righe'],
                'pezzi' => $conteggi['pezzi'],
                'aggiornato_il' => date('Y-m-d H:i', (int) @filemtime($percorso)),
            ];
        }

        // Dal più recente: a metà inventario il file che serve è quello su cui
        // si stava già lavorando, non il primo in ordine alfabetico.
        usort($files, static fn (array $a, array $b): int => strcmp($b['aggiornato_il'], $a['aggiornato_il']));

        return $files;
    }

    public function esiste(string $nome): bool
    {
        return is_file($this->percorso($nome));
    }

    public function crea(string $nome): void
    {
        $percorso = $this->percorso($nome);

        // 'x' fallisce se il file esiste: la verifica e la creazione avvengono
        // in una sola operazione atomica, e due richieste simultanee con lo
        // stesso nome non possono creare due volte lo stesso file (né,
        // peggio, troncare quello di chi è arrivato prima).
        $handle = @fopen($percorso, 'x');

        if ($handle === false) {
            if (is_file($percorso)) {
                throw new InventarioFileExistsException();
            }

            throw new InventarioWriteException(
                sprintf('Impossibile creare il file di inventario "%s".', $percorso)
            );
        }

        fclose($handle);
        @chmod($percorso, 0644);
    }

    /**
     * @return array{righe: int, pezzi: int, totale_articolo: int}
     */
    public function aggiungi(string $nome, string $ean, int $numero): array
    {
        $percorso = $this->percorso($nome);

        // 'r+' e non 'a': il file dev'essere già stato creato esplicitamente
        // dall'operatore. Se una scansione arriva con in sessione il nome di
        // un file cancellato nel frattempo, è meglio dirlo che ricrearlo
        // vuoto e far credere che l'inventario precedente sia sparito.
        $handle = @fopen($percorso, 'r+');

        if ($handle === false) {
            throw new InventarioFileNotFoundException();
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new InventarioWriteException('File di inventario occupato.');
            }

            $riga = $ean . self::SEPARATORE . $numero . self::FINE_RIGA;

            // Se il file non termina con un fine riga — scrittura interrotta a
            // metà, o ritocco a mano con un editor che non lo aggiunge — la
            // riga nuova si attaccherebbe alla precedente, fondendo due
            // scansioni in una riga illeggibile.
            $da_scrivere = $this->terminaConFineRiga($handle) ? $riga : self::FINE_RIGA . $riga;

            fseek($handle, 0, SEEK_END);
            $scritti = fwrite($handle, $da_scrivere);

            // Una scrittura parziale (disco pieno) lascerebbe una riga tronca
            // e un pezzo che l'operatore crede contato. Meglio un errore
            // esplicito, mentre ha ancora l'articolo in mano.
            if ($scritti !== strlen($da_scrivere)) {
                throw new InventarioWriteException(
                    sprintf('Scrittura incompleta su "%s": %s byte su %d.', $percorso, var_export($scritti, true), strlen($da_scrivere))
                );
            }

            fflush($handle);

            // Riletto sotto lo stesso lock: i totali mostrati all'operatore
            // comprendono con certezza la riga appena scritta e nessuna
            // scrittura altrui a metà.
            rewind($handle);
            $contenuto = stream_get_contents($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }

        $conteggi = $this->conta($contenuto === false ? '' : $contenuto);

        return [
            'righe' => $conteggi['righe'],
            'pezzi' => $conteggi['pezzi'],
            'totale_articolo' => $conteggi['per_ean'][$ean] ?? 0,
        ];
    }

    /**
     * @return array{righe: int, pezzi: int}
     */
    public function riepilogo(string $nome): array
    {
        $conteggi = $this->conta($this->contenuto($nome));

        return ['righe' => $conteggi['righe'], 'pezzi' => $conteggi['pezzi']];
    }

    public function contenuto(string $nome): string
    {
        $contenuto = @file_get_contents($this->percorso($nome));

        if ($contenuto === false) {
            throw new InventarioFileNotFoundException();
        }

        return $contenuto;
    }

    /**
     * Il nome è già stato validato dal controller; qui si ricontrolla perché
     * è l'ultimo punto prima di comporre un percorso sul filesystem, e un
     * chiamante futuro potrebbe dimenticarsene. La whitelist non ammette il
     * punto, quindi non esiste modo di risalire di una directory.
     */
    private function percorso(string $nome): string
    {
        if (!$this->nomi->isValido($nome)) {
            throw new InventarioFileNotFoundException();
        }

        return $this->directory . '/' . $nome . self::SUFFISSO;
    }

    private function terminaConFineRiga($handle): bool
    {
        fseek($handle, 0, SEEK_END);

        if (ftell($handle) === 0) {
            return true; // file vuoto: nessuna riga a cui attaccarsi
        }

        fseek($handle, -1, SEEK_END);

        return fread($handle, 1) === "\n";
    }

    /**
     * @return array{righe: int, pezzi: int, per_ean: array<string, int>}
     */
    private function conta(string $contenuto): array
    {
        $righe = 0;
        $pezzi = 0;
        $perEan = [];

        foreach (preg_split('/\r\n|\n|\r/', $contenuto) ?: [] as $riga) {
            if (trim($riga) === '') {
                continue;
            }

            $campi = preg_split('/[ \t]+/', trim($riga), 2);

            if ($campi === false || count($campi) < 2 || !$this->isIntero($campi[1])) {
                // Riga non interpretabile: non viene contata, ma nemmeno
                // scartata dal file. Il conteggio a schermo è un aiuto, non
                // l'autorità: quella resta il file.
                continue;
            }

            $ean = $campi[0];
            $numero = (int) $campi[1];

            $righe++;
            $pezzi += $numero;
            $perEan[$ean] = ($perEan[$ean] ?? 0) + $numero;
        }

        return ['righe' => $righe, 'pezzi' => $pezzi, 'per_ean' => $perEan];
    }

    private function isIntero(string $valore): bool
    {
        $valore = trim($valore);

        if (str_starts_with($valore, '-')) {
            $valore = substr($valore, 1);
        }

        return $valore !== '' && ctype_digit($valore);
    }
}
