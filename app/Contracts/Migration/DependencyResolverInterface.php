<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\TableConfig;

/**
 * Contrato de resolución de dependencias (orden topológico por FKs).
 */
interface DependencyResolverInterface
{
    /**
     * Devuelve las tablas ordenadas topológicamente según las FK del catálogo origen.
     *
     * @param  array<int, TableConfig> $tables
     * @return array<int, TableConfig>
     *
     * @throws \App\Exceptions\Migration\DependencyCycleException si el grafo contiene un ciclo.
     */
    public function resolveOrder(array $tables): array;
}
