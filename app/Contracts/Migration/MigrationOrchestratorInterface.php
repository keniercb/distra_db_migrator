<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;

/**
 * Contrato del orquestador de corridas de migración.
 */
interface MigrationOrchestratorInterface
{
    /**
     * Ejecuta la corrida completa (destinos × tablas) y devuelve el informe.
     *
     * @throws \App\Exceptions\Migration\DestinationNotFoundException
     * @throws \App\Exceptions\Migration\TableNotFoundException
     * @throws \App\Exceptions\Migration\ConcurrencyException
     * @throws \App\Exceptions\Migration\DependencyCycleException
     */
    public function run(MigrationRequest $request): MigrationReport;
}
