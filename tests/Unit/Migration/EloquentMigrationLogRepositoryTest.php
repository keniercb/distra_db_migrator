<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\DataTransferObjects\Migration\TableResult;
use App\Models\MigrationRun;
use App\Models\MigrationTableResult;
use App\Models\MigrationTarget;
use App\Repositories\Migration\EloquentMigrationLogRepository;

uses(Illuminate\Foundation\Testing\RefreshDatabase::class);

it('persiste el ciclo completo run → target → result', function () {
    $repository = new EloquentMigrationLogRepository();

    $destination = DestinationConfig::fromArray('sucursal_oeste', []);
    $request = new MigrationRequest(
        requestedDestinations: ['sucursal_oeste'],
        requestedTables: ['nom_pais', 'nom_moneda'],
        resolvedDestinations: ['sucursal_oeste'],
        resolvedTables: ['nom_pais', 'nom_moneda'],
    );

    $run = $repository->startRun($request);

    expect($run)->toBeInstanceOf(MigrationRun::class)
        ->and($run->status)->toBe('running')
        ->and($run->destinations_planned)->toBe(1)
        ->and($run->tables_planned)->toBe(2)
        ->and($run->uuid)->not->toBeEmpty();

    $target = $repository->startTarget($run, $destination);

    expect($target->status)->toBe('running')
        ->and($target->destination_key)->toBe('sucursal_oeste')
        ->and($run->targets()->count())->toBe(1);

    $result = TableResult::ok(
        table: 'nom_pais',
        rowsRead: 250,
        rowsInserted: 3,
        rowsUpdated: 247,
        chunksProcessed: 1,
        durationMs: 320,
    );

    $repository->recordTableResult($run, $target, $result);

    expect($target->results()->count())->toBe(1)
        ->and(MigrationTableResult::query()->value('rows_read'))->toBe(250)
        ->and(MigrationTableResult::query()->value('events'))->toBe([]);

    $repository->finishTarget($target, [
        'status' => 'completed',
        'tables_ok' => 1,
        'tables_failed' => 0,
        'rows_read' => 250,
        'rows_inserted' => 3,
        'rows_updated' => 247,
        'duration_ms' => 320,
        'error_message' => null,
    ]);

    expect($target->fresh()->status)->toBe('completed');

    $report = $repository->finishRun($run, [
        'status' => 'completed',
        'tables_ok' => 1,
        'tables_failed' => 0,
        'rows_read' => 250,
        'rows_inserted' => 3,
        'rows_updated' => 247,
        'duration_ms' => 320,
    ]);

    expect($report)->toBeInstanceOf(MigrationReport::class)
        ->and($report->status)->toBe('completed')
        ->and($report->targets)->toHaveCount(1)
        ->and($report->targets[0]['destination_key'])->toBe('sucursal_oeste')
        ->and($report->targets[0]['table_results'][0]['rows_inserted'])->toBe(3)
        ->and($run->fresh()->finished_at)->not->toBeNull();
});

it('acumula totales al cerrar target y run', function () {
    $repository = new EloquentMigrationLogRepository();

    $request = new MigrationRequest(
        resolvedDestinations: ['a', 'b'],
        resolvedTables: ['t1', 't2', 't3'],
    );

    $run = $repository->startRun($request);

    $rowsInserted = 0;
    $rowsUpdated = 0;
    $tablesOk = 0;
    $tablesFailed = 0;

    foreach (['a', 'b'] as $key) {
        $destination = DestinationConfig::fromArray($key, []);
        $target = $repository->startTarget($run, $destination);

        foreach (['t1' => 'ok', 't2' => 'failed', 't3' => 'ok'] as $table => $status) {
            $result = $status === 'ok'
                ? TableResult::ok($table, 10, 7, 3, 1, 5)
                : TableResult::failed($table, 'boom');

            $repository->recordTableResult($run, $target, $result);

            $rowsInserted += $result->rowsInserted;
            $rowsUpdated += $result->rowsUpdated;

            if ($status === 'ok') {
                $tablesOk++;
            } else {
                $tablesFailed++;
            }
        }

        $repository->finishTarget($target, [
            'status' => 'completed_with_errors',
            'tables_ok' => 2,
            'tables_failed' => 1,
            'rows_read' => 20,
            'rows_inserted' => 7,
            'rows_updated' => 3,
            'duration_ms' => 9,
            'error_message' => null,
        ]);
    }

    $report = $repository->finishRun($run, [
        'status' => 'completed_with_errors',
        'tables_ok' => $tablesOk,
        'tables_failed' => $tablesFailed,
        'rows_read' => 40,
        'rows_inserted' => $rowsInserted,
        'rows_updated' => $rowsUpdated,
        'duration_ms' => 18,
    ]);

    expect($report->totals['tables_ok'])->toBe(4)
        ->and($report->totals['tables_failed'])->toBe(2)
        ->and($report->totals['rows_inserted'])->toBe(14)
        ->and($report->targets)->toHaveCount(2)
        ->and($run->fresh()->total_rows_read)->toBe(40)
        ->and(MigrationTableResult::query()->count())->toBe(6);
});

it('registra events y errores de tablas fallidas', function () {
    $repository = new EloquentMigrationLogRepository();

    $destination = DestinationConfig::fromArray('oeste', []);
    $request = new MigrationRequest(resolvedDestinations: ['oeste'], resolvedTables: ['x']);
    $run = $repository->startRun($request);
    $target = $repository->startTarget($run, $destination);

    $result = new TableResult(
        table: 'x',
        status: 'failed',
        errorMessage: 'SQLSTATE[23505]',
        events: [['level' => 'warning', 'code' => 'demo', 'message' => 'aviso']],
    );

    $repository->recordTableResult($run, $target, $result);

    $row = MigrationTableResult::query()->first();

    expect($row->error_message)->toBe('SQLSTATE[23505]')
        ->and($row->events)->toBe([['level' => 'warning', 'code' => 'demo', 'message' => 'aviso']]);
});
