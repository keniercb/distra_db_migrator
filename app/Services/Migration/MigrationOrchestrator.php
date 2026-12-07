<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Contracts\Migration\DependencyResolverInterface;
use App\Contracts\Migration\DestinationRegistryInterface;
use App\Contracts\Migration\MigrationLogRepositoryInterface;
use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\Contracts\Migration\TableMigratorInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\DataTransferObjects\Migration\TableConfig;
use App\DataTransferObjects\Migration\TableResult;
use App\DataTransferObjects\Migration\TargetSummary;
use App\Exceptions\Migration\ConcurrencyException;
use App\Exceptions\Migration\DependencyCycleException;
use App\Support\Migration\AdvisoryLockGuard;
use App\Support\Migration\TableConfigLoader;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use Throwable;

/**
 * Orquesta una corrida completa de migración (destinos × tablas) y materializa
 * el log en 3 niveles (RF-04). Los fallos de tabla o destino no abortan la
 * corrida (RF-05); la concurrencia sobre un destino se rechaza con 409 (RF-11).
 */
final class MigrationOrchestrator implements MigrationOrchestratorInterface
{
    public function __construct(
        private readonly MigrationLogRepositoryInterface $log,
        private readonly DestinationRegistryInterface $registry,
        private readonly TableConfigLoader $tables,
        private readonly DependencyResolverInterface $resolver,
        private readonly TableMigratorInterface $migrator,
        private readonly AdvisoryLockGuard $locks,
        private readonly bool $concurrencyGuard = true,
    ) {
    }

    public function run(MigrationRequest $request): MigrationReport
    {
        $destinations = $this->resolveDestinations($request);
        $tables = $this->tables->load($request->requestedTables);

        $resolved = $request->withResolved(array_keys($destinations), array_keys($tables));

        $this->acquireLocks($destinations);

        try {
            $run = $this->log->startRun($resolved);

            try {
                $orderedTables = $this->resolver->resolveOrder(array_values($tables));
            } catch (DependencyCycleException $exception) {
                $this->log->finishRun($run, $this->failedSummary($resolved));

                throw $exception;
            }

            $runStartedAt = hrtime(true);
            $tablesOk = 0;
            $tablesFailed = 0;
            $rowsRead = 0;
            $rowsInserted = 0;
            $rowsUpdated = 0;
            $targetStatuses = [];

            foreach ($destinations as $destination) {
                $summary = $this->migrateDestination($run, $destination, $orderedTables);

                $tablesOk += $summary->tablesOk;
                $tablesFailed += $summary->tablesFailed;
                $rowsRead += $summary->rowsRead;
                $rowsInserted += $summary->rowsInserted;
                $rowsUpdated += $summary->rowsUpdated;
                $targetStatuses[] = $summary->status;
            }

            $durationMs = (int) round((hrtime(true) - $runStartedAt) / 1e6);

            return $this->log->finishRun($run, [
                'status' => $this->resolveRunStatus($targetStatuses),
                'tables_ok' => $tablesOk,
                'tables_failed' => $tablesFailed,
                'rows_read' => $rowsRead,
                'rows_inserted' => $rowsInserted,
                'rows_updated' => $rowsUpdated,
                'duration_ms' => $durationMs,
            ]);
        } finally {
            $this->releaseLocks($destinations);
        }
    }

    /**
     * Migra todas las tablas hacia un destino y registra el resultado.
     *
     * @param  list<TableConfig> $orderedTables
     */
    private function migrateDestination(
        MigrationRun $run,
        DestinationConfig $destination,
        array $orderedTables,
    ): TargetSummary {
        $target = $this->log->startTarget($run, $destination);
        $targetStartedAt = hrtime(true);

        $summary = new TargetSummary(destinationKey: $destination->key, status: 'running');

        try {
            foreach ($orderedTables as $table) {
                try {
                    $result = $this->migrator->migrate($table, $destination);
                } catch (Throwable $exception) {
                    $result = TableResult::failed($table->name, $exception->getMessage());
                }

                $this->log->recordTableResult($run, $target, $result);
                $summary = $summary->push($result);
            }
        } catch (Throwable $exception) {
            // Fallo del destino (p. ej. de conectividad): la corrida continúa (RF-05).
            $summary = $summary->withErrors($exception->getMessage());
        }

        $summary = $summary->withDuration(
            (int) round((hrtime(true) - $targetStartedAt) / 1e6),
        )->withStatus();

        $this->log->finishTarget($target, $summary->toArray());

        return $summary;
    }

    /**
     * @param  array<string, DestinationConfig> $destinations
     * @return array<string, DestinationConfig>
     */
    private function resolveDestinations(MigrationRequest $request): array
    {
        $requested = $request->requestedDestinations;

        if ($requested === null || $requested === []) {
            return $this->registry->enabled();
        }

        $destinations = [];

        foreach ($requested as $key) {
            $destination = $this->registry->get((string) $key);
            $destinations[$destination->key] = $destination;
        }

        return $destinations;
    }

    /**
     * Adquiere los advisory locks de todos los destinos; si alguno falla,
     * libera los adquiridos y lanza ConcurrencyException (409).
     *
     * @param  array<string, DestinationConfig> $destinations
     *
     * @throws ConcurrencyException
     */
    private function acquireLocks(array $destinations): void
    {
        if (! $this->concurrencyGuard) {
            return;
        }

        $acquired = [];

        try {
            foreach (array_keys($destinations) as $key) {
                if (! $this->locks->acquire($key)) {
                    throw ConcurrencyException::activeRun($key);
                }

                $acquired[] = $key;
            }
        } catch (ConcurrencyException $exception) {
            foreach ($acquired as $key) {
                $this->locks->release($key);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, DestinationConfig> $destinations
     */
    private function releaseLocks(array $destinations): void
    {
        if (! $this->concurrencyGuard) {
            return;
        }

        foreach (array_keys($destinations) as $key) {
            $this->locks->release($key);
        }
    }

    /**
     * Estado de la corrida según los estados de sus destinos (§5.2).
     *
     * @param  list<string> $targetStatuses
     */
    private function resolveRunStatus(array $targetStatuses): string
    {
        if ($targetStatuses === []) {
            return 'completed';
        }

        if (in_array('failed', $targetStatuses, true) && ! in_array('completed', $targetStatuses, true)) {
            return 'failed';
        }

        foreach ($targetStatuses as $status) {
            if ($status !== 'completed') {
                return 'completed_with_errors';
            }
        }

        return 'completed';
    }

    /**
     * Resumen de corrida fallida (ciclo de dependencias).
     *
     * @return array{status: string, tables_ok: int, tables_failed: int, rows_read: int, rows_inserted: int, rows_updated: int, duration_ms: int}
     */
    private function failedSummary(MigrationRequest $request): array
    {
        return [
            'status' => 'failed',
            'tables_ok' => 0,
            'tables_failed' => count($request->resolvedTables),
            'rows_read' => 0,
            'rows_inserted' => 0,
            'rows_updated' => 0,
            'duration_ms' => 0,
        ];
    }
}
