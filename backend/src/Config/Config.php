<?php

declare(strict_types=1);

namespace App\Config;

/**
 * Configurazione applicativa: variabili d'ambiente + mappatura tabelle.
 * Le variabili sono lette dall'ambiente del processo (env_file di Docker) con
 * fallback alla lettura diretta di un file .env, cosi' la classe funziona
 * anche fuori da Docker (es. lint/test locali).
 */
final class Config
{
    /**
     * @param array<string, string> $values
     */
    private function __construct(private readonly array $values)
    {
    }

    public static function fromEnvFile(string $path): self
    {
        $values = getenv();

        if (is_readable($path)) {
            $parsed = parse_ini_file($path, false, INI_SCANNER_RAW);
            if (is_array($parsed)) {
                $values += $parsed;
            }
        }

        return new self($values);
    }

    private function get(string $key, ?string $default = null): ?string
    {
        $value = $this->values[$key] ?? $default;

        return $value === null ? null : (string) $value;
    }

    private function getInt(string $key, int $default): int
    {
        $value = $this->get($key);

        return $value === null ? $default : (int) $value;
    }

    private function getBool(string $key, bool $default): bool
    {
        $value = $this->get($key);

        if ($value === null) {
            return $default;
        }

        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    // --- Applicazione ----------------------------------------------------
    public function timezone(): string
    {
        return $this->get('APP_TIMEZONE', 'Europe/Rome');
    }

    /**
     * Quale delle due applicazioni serve questo backend: "vendite" o
     * "inventario". L'immagine è la stessa, e da questo valore dipende quali
     * rotte esistono (vedi public/index.php).
     *
     * Non è solo ordine: il backend di VENDITE non ha alcuna directory dati
     * montata e quello di INVENTARIO ha credenziali MariaDB che non possono
     * scrivere su "vendite". Esporre a ciascuno solo le proprie rotte evita
     * che un errore di configurazione del reverse proxy si manifesti come un
     * guasto oscuro invece che come un 404.
     */
    public function appModule(): string
    {
        return $this->get('APP_MODULE', 'vendite');
    }

    // --- Inventario ----------------------------------------------------------
    public function inventarioDataDir(): string
    {
        return $this->get('INVENTARIO_DATA_DIR', '/var/lib/app/inventario');
    }

    // --- Database legacy (MariaDB remoto) -----------------------------------
    /**
     * Il valore predefinito è l'indirizzo WireGuard, non il nome pubblico
     * db.example.com: se DB_HOST mancasse — un container avviato a mano,
     * un env_file dimenticato — il fallback deve essere il percorso cifrato.
     * Con il nome pubblico l'applicazione funzionerebbe lo stesso, in chiaro,
     * e nessuno se ne accorgerebbe: è esattamente la regressione silenziosa
     * che le utenze dedicate di INVENTARIO e PRODOTTO (raggiungibili solo da
     * 10.10.0.4) rendono impossibile, e che qui va evitata anche per VENDITE,
     * la cui utenza ha ancora entrambi gli accessi.
     */
    public function dbHost(): string
    {
        return $this->get('DB_HOST', '10.10.0.2');
    }

    public function dbPort(): int
    {
        return $this->getInt('DB_PORT', 3306);
    }

    public function dbDatabase(): string
    {
        return $this->get('DB_DATABASE', '');
    }

    public function dbUsername(): string
    {
        return $this->get('DB_USERNAME', '');
    }

    public function dbPassword(): string
    {
        return $this->get('DB_PASSWORD', '');
    }

    public function dbCharset(): string
    {
        return $this->get('DB_CHARSET', 'utf8mb4');
    }

    public function dbConnectTimeout(): int
    {
        return $this->getInt('DB_CONNECT_TIMEOUT', 5);
    }

    public function dbSsl(): bool
    {
        return $this->getBool('DB_SSL', true);
    }

    public function dbSslCa(): ?string
    {
        return $this->get('DB_SSL_CA');
    }

    // --- Mappatura tabelle usate (nomi reali schema legacy) --------------------
    public function tableMerci(): string
    {
        return $this->get('DB_MERCI', 'merci');
    }

    public function tableVendite(): string
    {
        return $this->get('DB_VENDITE', 'vendite');
    }

    // --- Tabelle della scheda articolo (solo PRODOTTO) ------------------------
    // Le nove tabelle unite dalla JOIN di ProductRepository, e nessun'altra.
    // Il progetto da cui PRODOTTO proviene ne mappava ventitré — comprese
    // clienti, ordini_web, tessere
    // e coupons, che non ha mai interrogato: configurazione morta che faceva
    // sembrare l'applicazione in rapporto con i dati dei clienti quando non lo
    // è. Le altre quattordici sono state lasciate indietro di proposito; questo
    // elenco è anche la lista esatta dei permessi SELECT da concedere
    // all'utenza di sola lettura.
    public function tableExtMerci(): string
    {
        return $this->get('DB_EXTMERCI', 'extmerci');
    }

    public function tableTipoMerce(): string
    {
        return $this->get('DB_TIPO_MERCE', 'tipoMerce');
    }

    public function tableClassificazioneArticoli(): string
    {
        return $this->get('DB_CLASSIFICAZIONE_ARTICOLI', 'classificazioneArticoli');
    }

    public function tableFornitori(): string
    {
        return $this->get('DB_FORNITORI', 'fornitori');
    }

    public function tableProduttori(): string
    {
        return $this->get('DB_PRODUTTORI', 'produttori');
    }

    public function tableMateriali(): string
    {
        return $this->get('DB_MATERIALI', 'materiali');
    }

    public function tableCondizione(): string
    {
        return $this->get('DB_CONDIZIONE', 'condizione');
    }

    public function tableAliquotaIva(): string
    {
        return $this->get('DB_ALIQUOTAIVA', 'aliquotaiva');
    }

    // --- Asset esterni (solo PRODOTTO) ---------------------------------------
    public function imgBaseUrl(): string
    {
        return $this->get('IMG_BASE_URL', 'https://immagini.example.com/IMG/');
    }

    // --- Autenticazione (SQLite dedicato, separato dal DB legacy) --------------
    public function authSqlitePath(): string
    {
        return $this->get('AUTH_SQLITE_PATH', '/var/lib/app/auth/auth.sqlite');
    }

    public function sessionLifetimeSeconds(): int
    {
        return $this->getInt('SESSION_LIFETIME_SECONDS', 28800);
    }

    public function sessionCookieName(): string
    {
        return $this->get('SESSION_COOKIE_NAME', 'vendite_session');
    }

    // --- Logging -------------------------------------------------------------
    public function logPath(): string
    {
        return $this->get('LOG_PATH', '/var/log/app/app.log');
    }

    public function logLevel(): string
    {
        return $this->get('LOG_LEVEL', 'error');
    }
}
