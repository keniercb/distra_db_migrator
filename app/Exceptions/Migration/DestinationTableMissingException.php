<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * La tabla no existe en el destino (la tabla se marca skipped, no failed).
 */
class DestinationTableMissingException extends MigrationException
{
    public static function missing(string $table, string $destinationKey): self
    {
        return new self("La tabla '{$table}' no existe en el destino '{$destinationKey}'.");
    }
}
