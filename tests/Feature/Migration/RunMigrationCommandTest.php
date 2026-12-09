<?php

declare(strict_types=1);

use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\Exceptions\Migration\ConcurrencyException;
use App\Repositories\Migration\Fakes\FakeAdvisoryLockGuard;
use App\Repositories\Migration\Fakes\FakeDestinationRegistry;
use App\Repositories\Migration\Fakes\FakeTableMigrator;
use App\Repositories\Migration\Fakes\InMemoryMigrationLogRepository;
use App\Repositories\Migration\Fakes\PassthroughDependencyResolver;
use App\Services\Migration\MigrationOrchestrator;
use App\Support\Migration\TableConfigLoader;

/**
 * Orquestador real con dobles de prueba (mismo enfoque que RunScheduledMigrationTest):
 * las TABLAS provienen de config('data_migration.tables') — justo lo que el
 * comando debe leer desde la configuración.
 *
 * @return array{0: MigrationOrchestrator, 1: InMemoryMigrationLogRepository, 2: FakeTableMigrator}
 */
function commandOrchestrator(FakeTableMigrator $migrator, array $tables): array
{
    config(['data_migration.tables' => $tables, 'data_migration.excluded' => []]);

    $log = new InMemoryMigrationLogRepository();

    $orchestrator = new MigrationOrchestrator(
        log: $log,
        registry: new FakeDestinationRegistry(commandDestinations()),
        tables: new TableConfigLoader(),
        resolver: new PassthroughDependencyResolver(),
        migrator: $migrator,
        locks: new FakeAdvisoryLockGuard(),
        concurrencyGuard: true,
    );

    return [$orchestrator, $log, $migrator];
}

/** @return array<string, DestinationConfig> */
function commandDestinations(): array
{
    return [
        'sucursal_oeste' => DestinationConfig::fromArray('sucursal_oeste', ['database' => 'dm_oeste']),
        'sucursal_este' => DestinationConfig::fromArray('sucursal_este', ['database' => 'dm_este']),
    ];
}

it('ejecuta la migración leyendo destinos y tablas desde la configuración (sin opciones)', function () {
    [$orchestrator, $log, $migrator] = commandOrchestrator(new FakeTableMigrator(), [
        'nom_pais' => ['conflict_columns' => ['idpais']],
        'nom_moneda' => ['conflict_columns' => ['idmoneda']],
    ]);

    app()->instance(MigrationOrchestratorInterface::class, $orchestrator);

    $this->artisan('data-migration:run')
        ->expectsOutputToContain('Corrida #1')
        ->expectsOutputToContain('estado: completed')
        ->assertExitCode(0);

    // 2 destinos × 2 tablas de la configuración, sin filtrar.
    expect($migrator->calls)->toHaveCount(4)
        ->and($migrator->calls[0])->toBe(['destination' => 'sucursal_oeste', 'table' => 'nom_pais'])
        ->and($migrator->calls[3])->toBe(['destination' => 'sucursal_este', 'table' => 'nom_moneda']);

    $run = $log->storage[1]['run'];

    expect($run->triggered_by)->toBe('artisan:data-migration:run')
        ->and($run->destinations_planned)->toBe(2)
        ->and($run->tables_planned)->toBe(2)
        ->and($log->storage[1]['targets'])->toHaveCount(2);
});

it('estrecha el alcance con --destinations y --tables separadas por comas (RF-09)', function () {
    [$orchestrator, $log, $migrator] = commandOrchestrator(new FakeTableMigrator(), [
        'nom_pais' => ['conflict_columns' => ['idpais']],
        'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        'nom_indicador' => ['conflict_columns' => ['idindicador']],
    ]);

    app()->instance(MigrationOrchestratorInterface::class, $orchestrator);

    $this->artisan('data-migration:run', [
        '--destinations' => 'sucursal_este',
        '--tables' => 'nom_pais, nom_moneda',   // coma con espacio: recorte por elemento.
    ])
        ->expectsOutputToContain('estado: completed')
        ->assertExitCode(0);

    $run = $log->storage[1]['run'];

    expect($migrator->calls)->toHaveCount(2)
        ->and(collect($migrator->calls)->pluck('table')->all())->toBe(['nom_pais', 'nom_moneda'])
        ->and(collect($migrator->calls)->pluck('destination')->unique()->values()->all())->toBe(['sucursal_este'])
        ->and($run->destinations_planned)->toBe(1)
        ->and($run->tables_planned)->toBe(2);
});

it('termina con exit code 1 y muestra el detalle de tablas fallidas (RF-05)', function () {
    $migrator = new FakeTableMigrator();
    $migrator->failOn('sucursal_oeste', 'nom_moneda', 'upsert inyectado fallido');

    [$orchestrator, $log] = commandOrchestrator($migrator, [
        'nom_pais' => ['conflict_columns' => ['idpais']],
        'nom_moneda' => ['conflict_columns' => ['idmoneda']],
    ]);

    app()->instance(MigrationOrchestratorInterface::class, $orchestrator);

    $this->artisan('data-migration:run')
        ->expectsOutputToContain('estado: completed_with_errors')
        ->expectsOutputToContain('sucursal_oeste::nom_moneda')
        ->expectsOutputToContain('upsert inyectado fallido')
        ->assertExitCode(1);

    // La corrida continuó tabla a tabla y quedó íntegra en el log de 3 niveles.
    expect($log->storage[1]['run']->status)->toBe('completed_with_errors')
        ->and($log->storage[1]['targets'][1]['target']->tables_failed)->toBe(1);
});

it('renderiza el informe por destino y traduce la petición CLI al orquestador', function () {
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
                'table_results' => [],
            ],
            [
                'destination_key' => 'sucursal_este',
                'status' => 'completed_with_errors',
                'tables_ok' => 118,
                'tables_failed' => 1,
                'rows_inserted' => 0,
                'rows_updated' => 0,
                'duration_ms' => 5000,
                'error_message' => null,
                'table_results' => [
                    [
                        'table' => 'nom_indicador',
                        'status' => 'failed',
                        'rows_read' => 0,
                        'rows_inserted' => 0,
                        'rows_updated' => 0,
                        'chunks_processed' => 1,
                        'duration_ms' => 300,
                        'error_message' => 'SQLSTATE[23505]: unique violation inyectado',
                        'events' => [],
                    ],
                ],
            ],
        ],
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
                'trigger' => $request->triggeredBy,
            ];

            return $this->report;
        }
    });

    $this->artisan('data-migration:run', [
        '--destinations' => 'sucursal_oeste, sucursal_este',
    ])
        ->expectsOutputToContain('Corrida #1 (8f14e45f-ea0f-4b64-a9b3-9f7d0c2a1e55)')
        ->expectsOutputToContain('estado: completed_with_errors')
        ->expectsOutputToContain('sucursal_oeste')
        ->expectsOutputToContain('sucursal_este')
        ->expectsOutputToContain('Totales: 2 destino(s)')
        ->expectsOutputToContain('sucursal_este::nom_indicador')
        ->assertExitCode(1);

    expect($captured->calls[0]['destinations'])->toBe(['sucursal_oeste', 'sucursal_este'])
        ->and($captured->calls[0]['tables'])->toBeNull()
        ->and($captured->calls[0]['trigger'])->toBe('artisan:data-migration:run');
});

it('devuelve exit 1 con mensaje limpio cuando una tabla no está en config', function () {
    [$orchestrator] = commandOrchestrator(new FakeTableMigrator(), [
        'nom_pais' => ['conflict_columns' => ['idpais']],
    ]);

    app()->instance(MigrationOrchestratorInterface::class, $orchestrator);

    $this->artisan('data-migration:run', ['--tables' => 'tabla_fantasma'])
        ->expectsOutputToContain("La tabla 'tabla_fantasma' no está configurada en config/data_migration.php.")
        ->assertExitCode(1);
});

it('traduce la ConcurrencyException de corrida activa a exit 1 (RF-11)', function () {
    app()->instance(
        MigrationOrchestratorInterface::class,
        new class implements MigrationOrchestratorInterface {
            public function run(MigrationRequest $request): MigrationReport
            {
                throw ConcurrencyException::activeRun('sucursal_oeste');
            }
        },
    );

    $this->artisan('data-migration:run')
        ->expectsOutputToContain("Ya existe una corrida activa para el destino 'sucursal_oeste'.")
        ->assertExitCode(1);
});
