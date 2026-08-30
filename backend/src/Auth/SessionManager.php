<?php

declare(strict_types=1);

namespace App\Auth;

use App\Config\Config;
use App\Exception\UnauthorizedException;

/**
 * Sessione PHP nativa (cookie httpOnly+Secure+SameSite=Strict), con scadenza
 * per inattività calcolata lato server (sliding expiration su
 * $_SESSION['last_activity']). Nessun framework/libreria esterna: coerente
 * con lo stack minimale del resto del backend.
 */
final class SessionManager
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param bool $create true solo al login: crea una sessione nuova anche
     *        senza cookie in ingresso. Per tutte le altre richieste la
     *        sessione parte solo se il client presenta già il cookie —
     *        altrimenti ogni richiesta anonima (e /api/* è raggiungibile da
     *        Internet) lascerebbe un file di sessione vuoto sul tmpfs e un
     *        Set-Cookie inutile.
     */
    public function ensureStarted(bool $create = false): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        if (!$create && !isset($_COOKIE[$this->config->sessionCookieName()])) {
            return;
        }

        session_set_cookie_params([
            'lifetime' => 0, // cookie di sessione (scade alla chiusura del browser); la scadenza reale è lato server
            'path' => '/',
            'httponly' => true,
            'secure' => true,
            'samesite' => 'Strict',
        ]);
        session_name($this->config->sessionCookieName());
        session_start();
    }

    /**
     * @param array<string, mixed> $user
     */
    public function login(array $user): void
    {
        $this->ensureStarted(true);
        session_regenerate_id(true);

        $_SESSION['user_id'] = $user['id'];
        $_SESSION['email'] = $user['email'];
        $_SESSION['nome'] = $user['nome'];
        $_SESSION['last_activity'] = time();
    }

    public function logout(): void
    {
        $this->ensureStarted();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $_SESSION = [];
        $this->expireCookie();
        session_destroy();
    }

    /**
     * @return array{id: int, email: string, nome: ?string}
     *
     * @throws UnauthorizedException
     */
    public function requireUser(): array
    {
        $this->ensureStarted();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new UnauthorizedException();
        }

        $userId = $_SESSION['user_id'] ?? null;
        $lastActivity = $_SESSION['last_activity'] ?? null;

        if ($userId === null || $lastActivity === null) {
            throw new UnauthorizedException();
        }

        if (time() - (int) $lastActivity > $this->config->sessionLifetimeSeconds()) {
            $this->logout();
            throw new UnauthorizedException();
        }

        $_SESSION['last_activity'] = time();

        return [
            'id' => (int) $userId,
            'email' => (string) $_SESSION['email'],
            'nome' => isset($_SESSION['nome']) ? (string) $_SESSION['nome'] : null,
        ];
    }

    /**
     * Valore ricordato per la durata della sessione (INVENTARIO ci tiene il
     * file di lavoro attivo). Non usa un campo dedicato perché non è un dato
     * di autenticazione: è comodità d'uso, e alla scadenza della sessione
     * deve sparire insieme a tutto il resto.
     */
    public function ricorda(string $chiave, string $valore): void
    {
        $this->ensureStarted();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $_SESSION['app'][$chiave] = $valore;
    }

    public function ricordato(string $chiave): ?string
    {
        $this->ensureStarted();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }

        $valore = $_SESSION['app'][$chiave] ?? null;

        return is_string($valore) ? $valore : null;
    }

    public function dimentica(string $chiave): void
    {
        $this->ensureStarted();

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        unset($_SESSION['app'][$chiave]);
    }

    /**
     * session_destroy() cancella solo lo stato lato server: senza questo il
     * cookie resterebbe nel browser e continuerebbe a essere inviato ad ogni
     * richiesta (innocuo grazie a session.use_strict_mode, ma scorretto).
     */
    private function expireCookie(): void
    {
        if (headers_sent()) {
            return;
        }

        $params = session_get_cookie_params();
        setcookie($this->config->sessionCookieName(), '', [
            'expires' => time() - 3600,
            'path' => $params['path'],
            'domain' => $params['domain'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ]);
    }
}
