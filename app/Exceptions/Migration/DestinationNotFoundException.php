<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * Destino solicitado inexistente en config o no habilitado (HTTP 422).
 */
class DestinationNotFoundException extends MigrationException
{
    public static function notConfigured(string $key): self
    {
        return new self("El destino '{$key}' no está configurado en config/data_migration.php.");
    }

    public static function disabled(string $key): self
    {
        return new self("El destino '{$key}' está configurado pero deshabilitado (enabled = false).");
    }
}
