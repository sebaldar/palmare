<?php

declare(strict_types=1);

namespace App\Http;

final class Request
{
    /**
     * @param array<string, mixed> $body
     */
    private function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $body,
        private readonly string $clientIp,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');

        $raw = file_get_contents('php://input');
        $decoded = json_decode($raw !== false ? $raw : '', true);
        $body = is_array($decoded) ? $decoded : [];

        // REMOTE_ADDR arriva da nginx e viene già riscritto con l'IP reale
        // del client dal modulo realip (set_real_ip_from/real_ip_header in
        // docker/frontend/nginx.conf): qui non si legge mai X-Forwarded-For
        // direttamente, che sarebbe falsificabile dal client.
        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '-');

        return new self($method, $path, $body, $clientIp);
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function input(string $key): mixed
    {
        return $this->body[$key] ?? null;
    }

    public function clientIp(): string
    {
        return $this->clientIp;
    }
}
