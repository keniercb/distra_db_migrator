<?php

declare(strict_types=1);

use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('POST /run devuelve 200 con el informe completo (RF-06, síncrono)', function () {
    $report = MigrationReport::fromRun(
        runId: 1,
        uuid: '8f14e45f-ea0f-4b64-a9b3-9f7d0c2a1e55',
        status: 'completed_with_errors',
        totals: [
            'destinations' => 2,
            'tables_planned' => 119,
            'tables_ok' => 237,
            'tables_failed' => 1,
            'rows_read' => 16076,
            'rows_inserted' => 15234,
            'rows_updated' => 842,
        ],
        targets: [
            [
                'destination_key' => 'sucursal_oeste',
                'status' => 'completed',
                'tables_ok' => 119,
                'tables_failed' => 0,
                'rows_inserted' => 15234,
                'rows_updated' => 842,
                'duration_ms' => 128000,
                'error_message' => null,
                'table_results' => [
                    [
                        'table' => 'nom_pais',
                        'status' => 'ok',
                        'rows_read' => 250,
                        'rows_inserted' => 3,
                        'rows_updated' => 247,
                        'chunks_processed' => 1,
                        'duration_ms' => 320,
                        'error_message' => null,
                        'events' => [],
                    ],
                ],
            ],
            [
                'destination_key' => 'sucursal_este',
                'status' => 'failed',
                'tables_ok' => 118,
                'tables_failed' => 1,
                'rows_inserted' => 0,
                'rows_updated' => 0,
                'duration_ms' => 5000,
                'error_message' => 'SQLSTATE[08006]: connection failed',
                'table_results' => [],
            ],
        ],
        startedAt: '2026-12-06T10:00:00-04:00',
        finishedAt: '2026-12-06T10:02:13-04:00',
        durationMs: 133000,
    );

    $captured = new stdClass();
    $captured->calls = [];

    app()->instance(MigrationOrchestratorInterface::class, new class ($report, $captured) implements MigrationOrchestratorInterface {
        public function __construct(
            private readonly MigrationReport $report,
            private readonly stdClass $captured,
        ) {
        }

        public function run(MigrationRequest $request): MigrationReport
        {
            $this->captured->calls[] = [
                'destinations' => $request->requestedDestinations,
                'tables' => $request->requestedTables,
            ];

            return $this->report;
        }
    });

    $response = $this->postJson('/api/v1/datamigrations/run', [
        'destinations' => ['sucursal_oeste', 'sucursal_este'],
        'tables' => ['nom_pais', 'nom_moneda', 'nom_indicador'],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.id', 1)
        ->assertJsonPath('data.uuid', '8f14e45f-ea0f-4b64-a9b3-9f7d0c2a1e55')
        ->assertJsonPath('data.status', 'completed_with_errors')
        ->assertJsonPath('data.duration_ms', 133000)
        ->assertJsonPath('data.totals.rows_inserted', 15234)
        ->assertJsonPath('data.targets.0.destination_key', 'sucursal_oeste')
        ->assertJsonPath('data.targets.0.table_results.0.table', 'nom_pais')
        ->assertJsonPath('data.targets.1.status', 'failed');

    expect($captured->calls[0]['destinations'])->toBe(['sucursal_oeste', 'sucursal_este'])
        ->and($captured->calls[0]['tables'])->toBe(['nom_pais', 'nom_moneda', 'nom_indicador']);
});

it('POST /run con payload vacío ejecuta todos los destinos y tablas', function () {
    $report = MigrationReport::fromRun(
        runId: 2,
        uuid: null,
        status: 'completed',
        totals: [
            'destinations' => 2,
            'tables_planned' => 119,
            'tables_ok' => 238,
            'tables_failed' => 0,
            'rows_read' => 16076,
            'rows_inserted' => 16076,
            'rows_updated' => 0,
        ],
        targets: [],
    );

    $captured = new stdClass();
    $captured->calls = [];

    app()->instance(MigrationOrchestratorInterface::class, new class ($report, $captured) implements MigrationOrchestratorInterface {
        public function __construct(
            private readonly MigrationReport $report,
            private readonly stdClass $captured,
        ) {
        }

        public function run(MigrationRequest $request): MigrationReport
        {
            $this->captured->calls[] = [
                'destinations' => $request->requestedDestinations,
                'tables' => $request->requestedTables,
            ];

            return $this->report;
        }
    });

    $this->postJson('/api/v1/datamigrations/run', [])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed');

    expect($captured->calls[0]['destinations'])->toBeNull()
        ->and($captured->calls[0]['tables'])->toBeNull();
});

it('rechaza destinos inexistentes con 422', function () {
    $this->postJson('/api/v1/datamigrations/run', [
        'destinations' => ['sucursal_norte'],
    ])->assertStatus(422)->assertJsonValidationErrors(['destinations.0']);
});

it('rechaza tablas inexistentes o excluidas con 422', function () {
    $this->postJson('/api/v1/datamigrations/run', [
        'tables' => ['tabla_fantasma'],
    ])->assertStatus(422)->assertJsonValidationErrors(['tables.0']);

    $this->postJson('/api/v1/datamigrations/run', [
        'tables' => ['his_tasa'], // sin PK: excluida (RF-12)
    ])->assertStatus(422)->assertJsonValidationErrors(['tables.0']);
});

it('traduce la ConcurrencyException a 409 (RF-11)', function () {
    app()->instance(
        MigrationOrchestratorInterface::class,
        new class implements MigrationOrchestratorInterface {
            public function run(MigrationRequest $request): MigrationReport
            {
                throw App\Exceptions\Migration\ConcurrencyException::activeRun('sucursal_oeste');
            }
        },
    );

    $this->postJson('/api/v1/datamigrations/run', ['destinations' => ['sucursal_oeste']])
        ->assertStatus(409)
        ->assertJsonPath('message', "Ya existe una corrida activa para el destino 'sucursal_oeste'.");
});

it('traduce excepciones de dominio a 422', function () {
    app()->instance(
        MigrationOrchestratorInterface::class,
        new class implements MigrationOrchestratorInterface {
            public function run(MigrationRequest $request): MigrationReport
            {
                throw App\Exceptions\Migration\TableNotFoundException::notConfigured('tabla_fantasma');
            }
        },
    );

    $this->postJson('/api/v1/datamigrations/run', [])
        ->assertStatus(422)
        ->assertJsonPath('message', "La tabla 'tabla_fantasma' no está configurada en config/data_migration.php.");
});
