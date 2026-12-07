<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * Ciclo de dependencias no resolvible por orden topológico.
 */
class DependencyCycleException extends MigrationException
{
    /**
     * @param list<string> $cycle Tablas involucradas en el ciclo.
     */
    public static function detected(array $cycle): self
    {
        return new self(
            'Ciclo de dependencias detectado entre tablas: '.implode(' -> ', $cycle)
            .'. Declare depends_on manualmente en config/data_migration.php para desambiguarlo.'
        );
    }
}
