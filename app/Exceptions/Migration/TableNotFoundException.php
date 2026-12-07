<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * Tabla solicitada inexistente en config o excluida (HTTP 422).
 */
class TableNotFoundException extends MigrationException
{
    public static function notConfigured(string $table): self
    {
        return new self("La tabla '{$table}' no está configurada en config/data_migration.php.");
    }

    public static function excluded(string $table): self
    {
        return new self("La tabla '{$table}' está excluida (sin PK: no admite ON CONFLICT).");
    }
}
