<?php

declare(strict_types=1);

namespace App\Tests;

use App\Config\Config;

final class TestConfig
{
    public static function withAuthPath(string $path): Config
    {
        putenv('AUTH_SQLITE_PATH=' . $path);

        // Percorso inesistente: Config ricade sull'ambiente di processo.
        return Config::fromEnvFile('/dev/null/inesistente');
    }
}
