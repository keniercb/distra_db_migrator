<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\DataTransferObjects\Migration\TableResult;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;

/**
 * Contrato del repositorio del log de migraciones (3 niveles).
 */
interface MigrationLogRepositoryInterface
{
    /**
     * Abre la corrida (nivel 1) y la persiste en estado running.
     */
    public function startRun(MigrationRequest $request): MigrationRun;

    /**
     * Abre el registro del destino (nivel 2) dentro de la corrida.
     */
    public function startTarget(MigrationRun $run, DestinationConfig $destination): MigrationTarget;

    /**
     * Registra el resultado de una tabla×destino (nivel 3).
     */
    public function recordTableResult(MigrationRun $run, MigrationTarget $target, TableResult $result): void;

    /**
     * Cierra el registro del destino con su resumen.
     *
     * @param  array{status: string, tables_ok: int, tables_failed: int, rows_inserted: int, rows_updated: int, rows_read: int, duration_ms: int, error_message: string|null} $summary
     */
    public function finishTarget(MigrationTarget $target, array $summary): void;

    /**
     * Cierra la corrida con sus totales y materializa el informe consolidado.
     *
     * @param  array{status: string, tables_ok: int, tables_failed: int, rows_read: int, rows_inserted: int, rows_updated: int, duration_ms: int} $summary
     */
    public function finishRun(MigrationRun $run, array $summary): MigrationReport;
}
