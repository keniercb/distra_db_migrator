<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\MigrationLogRepositoryInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\DataTransferObjects\Migration\TableResult;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;

/**
 * Fake del log en memoria (sin BD): materializa modelos Eloquent sin persistirlos.
 * Para la persistencia real, EloquentMigrationLogRepository (tests 1 y 2).
 */
final class InMemoryMigrationLogRepository implements MigrationLogRepositoryInterface
{
    private int $runSequence = 0;

    private int $targetSequence = 0;

    /** @var array<int, array{run: MigrationRun, targets: array<int, array{target: MigrationTarget, results: list<TableResult>}>}> */
    public array $storage = [];

    public function startRun(MigrationRequest $request): MigrationRun
    {
        $run = new MigrationRun([
            'status' => 'running',
            'triggered_by' => $request->triggeredBy,
            'destinations_planned' => count($request->resolvedDestinations),
            'tables_planned' => count($request->resolvedTables),
        ]);
        $run->id = ++$this->runSequence;
        $run->uuid = 'in-memory-'.$run->id;
        $run->status = 'running';

        $this->storage[(int) $run->id] = ['run' => $run, 'targets' => []];

        return $run;
    }

    public function startTarget(MigrationRun $run, DestinationConfig $destination): MigrationTarget
    {
        $target = new MigrationTarget([
            'migration_run_id' => $run->id,
            'destination_key' => $destination->key,
            'connection_name' => $destination->connectionName(),
            'schema_name' => $destination->schema,
            'status' => 'running',
        ]);
        $target->id = ++$this->targetSequence;

        $this->storage[(int) $run->id]['targets'][(int) $target->id] = ['target' => $target, 'results' => []];

        return $target;
    }

    public function recordTableResult(MigrationRun $run, MigrationTarget $target, TableResult $result): void
    {
        $this->storage[(int) $run->id]['targets'][(int) $target->id]['results'][] = $result;
    }

    public function finishTarget(MigrationTarget $target, array $summary): void
    {
        $target->status = $summary['status'];
        $target->tables_ok = $summary['tables_ok'];
        $target->tables_failed = $summary['tables_failed'];
        $target->rows_inserted = $summary['rows_inserted'];
        $target->rows_updated = $summary['rows_updated'];
        $target->error_message = $summary['error_message'] ?? null;
        $target->duration_ms = $summary['duration_ms'];
    }

    public function finishRun(MigrationRun $run, array $summary): MigrationReport
    {
        $run->status = $summary['status'];
        $run->total_rows_read = $summary['rows_read'];
        $run->total_rows_inserted = $summary['rows_inserted'];
        $run->total_rows_updated = $summary['rows_updated'];
        $run->duration_ms = $summary['duration_ms'];

        $targets = [];

        foreach ($this->storage[(int) $run->id]['targets'] as $entry) {
            $targets[] = [
                'destination_key' => $entry['target']->destination_key,
                'status' => $entry['target']->status,
                'tables_ok' => $entry['target']->tables_ok,
                'tables_failed' => $entry['target']->tables_failed,
                'rows_inserted' => $entry['target']->rows_inserted,
                'rows_updated' => $entry['target']->rows_updated,
                'duration_ms' => $entry['target']->duration_ms,
                'error_message' => $entry['target']->error_message,
                'table_results' => array_map(
                    static fn (TableResult $result): array => $result->toArray(),
                    $entry['results'],
                ),
            ];
        }

        return MigrationReport::fromRun(
            runId: (int) $run->id,
            uuid: $run->uuid,
            status: (string) $run->status,
            totals: [
                'destinations' => $run->destinations_planned,
                'tables_planned' => $run->tables_planned,
                'tables_ok' => $summary['tables_ok'],
                'tables_failed' => $summary['tables_failed'],
                'rows_read' => $summary['rows_read'],
                'rows_inserted' => $summary['rows_inserted'],
                'rows_updated' => $summary['rows_updated'],
            ],
            targets: $targets,
            durationMs: $run->duration_ms,
        );
    }
}
