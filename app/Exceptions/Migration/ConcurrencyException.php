<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * Corrida concurrente sobre el mismo destino (advisory lock no adquirido → HTTP 409).
 */
class ConcurrencyException extends MigrationException
{
    public static function activeRun(string $destinationKey): self
    {
        return new self("Ya existe una corrida activa para el destino '{$destinationKey}'.");
    }
}
