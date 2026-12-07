<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\MigrationLogRepositoryInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\DataTransferObjects\Migration\TableResult;
use App\Models\MigrationRun;
use App\Models\MigrationTableResult;
use App\Models\MigrationTarget;
use Carbon\CarbonImmutable;

/**
 * Persistencia del log de migraciones con Eloquent (BD de la API).
 */
final class EloquentMigrationLogRepository implements MigrationLogRepositoryInterface
{
    public function startRun(MigrationRequest $request): MigrationRun
    {
        $run = new MigrationRun();
        $run->status = 'running';
        $run->triggered_by = $request->triggeredBy;
        $run->request_payload = [
            'destinations' => $request->requestedDestinations,
            'tables' => $request->requestedTables,
            'resolved_destinations' => $request->resolvedDestinations,
            'resolved_tables' => $request->resolvedTables,
        ];
        $run->destinations_planned = count($request->resolvedDestinations);
        $run->tables_planned = count($request->resolvedTables);
        $run->started_at = CarbonImmutable::now();
        $run->save();

        return $run->refresh();
    }

    public function startTarget(MigrationRun $run, DestinationConfig $destination): MigrationTarget
    {
        $target = new MigrationTarget();
        $target->migration_run_id = $run->id;
        $target->destination_key = $destination->key;
        $target->connection_name = $destination->connectionName();
        $target->schema_name = $destination->schema;
        $target->status = 'running';
        $target->started_at = CarbonImmutable::now();
        $target->save();

        return $target->refresh();
    }

    public function recordTableResult(MigrationRun $run, MigrationTarget $target, TableResult $result): void
    {
        MigrationTableResult::query()->updateOrCreate(
            [
                'migration_target_id' => $target->id,
                'table_name' => $result->table,
            ],
            [
                'migration_run_id' => $run->id,
                'strategy' => $result->strategy,
                'status' => $result->status,
                'rows_read' => $result->rowsRead,
                'rows_inserted' => $result->rowsInserted,
                'rows_updated' => $result->rowsUpdated,
                'chunks_processed' => $result->chunksProcessed,
                'duration_ms' => $result->durationMs,
                'error_message' => $result->errorMessage,
                'events' => $result->events ?: [],
            ],
        );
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
        $target->finished_at = CarbonImmutable::now();
        $target->save();
    }

    public function finishRun(MigrationRun $run, array $summary): MigrationReport
    {
        $run->status = $summary['status'];
        $run->total_rows_read = $summary['rows_read'];
        $run->total_rows_inserted = $summary['rows_inserted'];
        $run->total_rows_updated = $summary['rows_updated'];
        $run->duration_ms = $summary['duration_ms'];
        $run->finished_at = CarbonImmutable::now();
        $run->save();

        $targets = MigrationTarget::query()
            ->where('migration_run_id', $run->id)
            ->with('results')
            ->get();

        $targetPayloads = [];
        foreach ($targets as $target) {
            $targetPayloads[] = [
                'destination_key' => $target->destination_key,
                'status' => $target->status,
                'tables_ok' => $target->tables_ok,
                'tables_failed' => $target->tables_failed,
                'rows_inserted' => $target->rows_inserted,
                'rows_updated' => $target->rows_updated,
                'duration_ms' => $target->duration_ms,
                'error_message' => $target->error_message,
                'table_results' => $target->results
                    ->sortBy(fn (MigrationTableResult $r): string => $r->table_name)
                    ->values()
                    ->map(fn (MigrationTableResult $r): array => [
                        'table' => $r->table_name,
                        'status' => $r->status,
                        'rows_read' => $r->rows_read,
                        'rows_inserted' => $r->rows_inserted,
                        'rows_updated' => $r->rows_updated,
                        'chunks_processed' => $r->chunks_processed,
                        'duration_ms' => $r->duration_ms,
                        'error_message' => $r->error_message,
                        'events' => $r->events ?? [],
                    ])
                    ->all(),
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
            targets: $targetPayloads,
            startedAt: $run->started_at?->toISOString(),
            finishedAt: $run->finished_at?->toISOString(),
            durationMs: $run->duration_ms !== null ? (int) $run->duration_ms : null,
        );
    }
}
