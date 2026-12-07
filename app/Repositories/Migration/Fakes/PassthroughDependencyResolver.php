<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\DependencyResolverInterface;
use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\DependencyCycleException;

/**
 * Fake del resolver: mantiene el orden de entrada (o lanza un ciclo inyectado).
 */
final class PassthroughDependencyResolver implements DependencyResolverInterface
{
    public function __construct(
        private readonly bool $throwCycle = false,
    ) {
    }

    public function resolveOrder(array $tables): array
    {
        if ($this->throwCycle) {
            throw DependencyCycleException::detected(['a', 'b', 'a']);
        }

        return $tables;
    }
}
