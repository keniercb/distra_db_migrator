<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Petición de una corrida de migración (payload del endpoint /run).
 */
final class MigrationRequest
{
    /**
     * @param  list<string>|null   $requestedDestinations Subconjunto opcional de destination_keys.
     * @param  list<string>|null   $requestedTables      Subconjunto opcional de tablas.
     * @param  list<string>        $resolvedDestinations  Claves efectivas de la corrida (tras validar config).
     * @param  list<string>        $resolvedTables        Tablas efectivas de la corrida (tras validar config).
     */
    public function __construct(
        public ?array $requestedDestinations = null,
        public ?array $requestedTables = null,
        public array $resolvedDestinations = [],
        public array $resolvedTables = [],
        public string $triggeredBy = 'api',
    ) {
    }

    /**
     * Deriva la petición con los conjuntos resueltos por el orquestador.
     */
    public function withResolved(array $destinationKeys, array $tableNames): self
    {
        $clone = clone $this;
        $clone->resolvedDestinations = array_values($destinationKeys);
        $clone->resolvedTables = array_values($tableNames);

        return $clone;
    }

    /** @return array{destinations: list<string>|null, tables: list<string>|null} */
    public function payload(): array
    {
        return [
            'destinations' => $this->requestedDestinations,
            'tables' => $this->requestedTables,
        ];
    }
}
