<?php

declare(strict_types=1);

use App\Models\MigrationRun;
use App\Models\MigrationTableResult;
use App\Models\MigrationTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function seedFullRun(): MigrationRun
{
    $run = MigrationRun::create([
        'status' => 'completed_with_errors',
        'triggered_by' => 'api',
        'request_payload' => ['destinations' => null, 'tables' => ['nom_pais', 'nom_moneda']],
        'destinations_planned' => 2,
        'tables_planned' => 2,
        'total_rows_read' => 260,
        'total_rows_inserted' => 5,
        'total_rows_updated' => 255,
        'duration_ms' => 133000,
        'started_at' => now()->subMinutes(3),
        'finished_at' => now(),
    ]);

    foreach (['sucursal_oeste' => 'completed', 'sucursal_este' => 'failed'] as $key => $status) {
        $target = MigrationTarget::create([
            'migration_run_id' => $run->id,
            'destination_key' => $key,
            'connection_name' => 'dm_destination_'.$key,
            'schema_name' => 'mod_datosmaestros',
            'status' => $status,
            'tables_ok' => $status === 'completed' ? 2 : 1,
            'tables_failed' => $status === 'completed' ? 0 : 1,
            'rows_inserted' => $status === 'completed' ? 5 : 0,
            'rows_updated' => $status === 'completed' ? 255 : 0,
            'error_message' => $status === 'completed' ? null : 'SQLSTATE[08006]: connection failed',
            'duration_ms' => 1000,
            'started_at' => now()->subMinutes(3),
            'finished_at' => now(),
        ]);

        foreach (['nom_pais', 'nom_moneda'] as $table) {
            $failed = $status === 'failed' && $table === 'nom_moneda';

            MigrationTableResult::create([
                'migration_run_id' => $run->id,
                'migration_target_id' => $target->id,
                'table_name' => $table,
                'strategy' => 'upsert',
                'status' => $failed ? 'failed' : 'ok',
                'rows_read' => $failed ? 0 : 250,
                'rows_inserted' => $failed ? 0 : 3,
                'rows_updated' => $failed ? 0 : 247,
                'chunks_processed' => $failed ? 0 : 1,
                'duration_ms' => $failed ? null : 320,
                'error_message' => $failed ? 'SQLSTATE[08006]' : null,
                'events' => $failed ? [] : [['level' => 'warning', 'code' => 'demo', 'message' => 'aviso']],
                'started_at' => now()->subMinutes(3),
                'finished_at' => now(),
            ]);
        }
    }

    return $run->refresh();
}

it('GET /datamigrations devuelve el histórico paginado', function () {
    seedFullRun();

    $this->getJson('/api/v1/datamigrations')
        ->assertOk()
        ->assertJsonPath('data.0.status', 'completed_with_errors')
        ->assertJsonPath('data.0.destinations_planned', 2)
        ->assertJsonPath('data.0.totals.rows_read', 260)
        ->assertJsonStructure([
            'data' => [
                ['id', 'uuid', 'status', 'totals' => ['rows_read', 'rows_inserted', 'rows_updated']],
            ],
            'links',
            'meta',
        ]);
});

it('GET /datamigrations/{id} devuelve el detalle en 3 niveles', function () {
    $run = seedFullRun();

    $response = $this->getJson("/api/v1/datamigrations/{$run->id}");

    $response->assertOk()
        ->assertJsonPath('data.id', $run->id)
        ->assertJsonPath('data.status', 'completed_with_errors')
        ->assertJsonPath('data.targets.0.destination_key', 'sucursal_oeste')
        ->assertJsonPath('data.targets.1.destination_key', 'sucursal_este')
        ->assertJsonPath('data.targets.0.table_results.0.table', 'nom_pais')
        ->assertJsonPath('data.targets.1.table_results.1.status', 'failed')
        ->assertJsonPath('data.targets.1.error_message', 'SQLSTATE[08006]: connection failed');
});

it('GET /datamigrations/{id}/targets/{key} devuelve el detalle del destino', function () {
    $run = seedFullRun();

    $this->getJson("/api/v1/datamigrations/{$run->id}/targets/sucursal_oeste")
        ->assertOk()
        ->assertJsonPath('data.destination_key', 'sucursal_oeste')
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.tables_ok', 2)
        ->assertJsonPath('data.table_results.1.table', 'nom_moneda');

    $this->getJson("/api/v1/datamigrations/{$run->id}/targets/inexistente")
        ->assertNotFound();
});

it('devuelve 404 para corridas inexistentes', function () {
    $this->getJson('/api/v1/datamigrations/999999')->assertNotFound();
});
