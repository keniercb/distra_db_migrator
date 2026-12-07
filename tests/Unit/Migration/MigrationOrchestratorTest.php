<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\Exceptions\Migration\ConcurrencyException;
use App\Exceptions\Migration\DestinationNotFoundException;
use App\Exceptions\Migration\TableNotFoundException;
use App\Repositories\Migration\Fakes\FakeAdvisoryLockGuard;
use App\Repositories\Migration\Fakes\FakeDestinationRegistry;
use App\Repositories\Migration\Fakes\FakeTableMigrator;
use App\Repositories\Migration\Fakes\InMemoryMigrationLogRepository;
use App\Repositories\Migration\Fakes\PassthroughDependencyResolver;
use App\Services\Migration\MigrationOrchestrator;
use App\Support\Migration\TableConfigLoader;

function orchestratorWith(
    array $tables,
    array $destinations,
    FakeTableMigrator $migrator,
    FakeAdvisoryLockGuard $locks = new FakeAdvisoryLockGuard(),
    bool $throwCycle = false,
): array {
    config(['data_migration.tables' => $tables, 'data_migration.excluded' => []]);

    $registry = new FakeDestinationRegistry($destinations);

    $orchestrator = new MigrationOrchestrator(
        log: new InMemoryMigrationLogRepository(),
        registry: $registry,
        tables: new TableConfigLoader(),
        resolver: new PassthroughDependencyResolver($throwCycle),
        migrator: $migrator,
        locks: $locks,
        concurrencyGuard: true,
    );

    return [$orchestrator, $registry];
}

function destinationsForOrchestrator(): array
{
    return [
        'oeste' => DestinationConfig::fromArray('oeste', ['database' => 'dm_oeste']),
        'este' => DestinationConfig::fromArray('este', ['database' => 'dm_este']),
    ];
}

it('ejecuta la corrida completa: N destinos × M tablas con informe consolidado', function () {
    [$orchestrator] = orchestratorWith(
        [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        ],
        destinationsForOrchestrator(),
        new FakeTableMigrator(),
    );

    $report = $orchestrator->run(new MigrationRequest());

    expect($report->status)->toBe('completed')
        ->and($report->totals['destinations'])->toBe(2)
        ->and($report->totals['tables_planned'])->toBe(2)
        ->and($report->totals['tables_ok'])->toBe(4)
        ->and($report->targets)->toHaveCount(2)
        ->and($report->targets[0]['destination_key'])->toBe('oeste')
        ->and($report->targets[0]['table_results'])->toHaveCount(2);
});

it('continúa con otros destinos y tablas cuando uno falla (RF-05)', function () {
    $migrator = new FakeTableMigrator();
    $migrator->failOn('este', 'nom_pais', 'SQLSTATE[08006]: connection failed');

    [$orchestrator] = orchestratorWith(
        [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        ],
        destinationsForOrchestrator(),
        $migrator,
    );

    $report = $orchestrator->run(new MigrationRequest());

    expect($report->status)->toBe('completed_with_errors')
        ->and($report->totals['tables_ok'])->toBe(3)
        ->and($report->totals['tables_failed'])->toBe(1);

    $este = collect($report->targets)->first(fn (array $t): bool => $t['destination_key'] === 'este');

    expect($este['status'])->toBe('completed_with_errors')
        ->and($este['table_results'][0]['status'])->toBe('failed')
        ->and($este['table_results'][0]['error_message'])->toBe('SQLSTATE[08006]: connection failed');
});

it('rechaza corridas concurrentes con advisory lock y libera los adquiridos (RF-11)', function () {
    $locks = new FakeAdvisoryLockGuard();
    $locks->deny = ['este']; // el segundo destino está ocupado

    [$orchestrator] = orchestratorWith(
        ['nom_pais' => ['conflict_columns' => ['idpais']]],
        destinationsForOrchestrator(),
        new FakeTableMigrator(),
        $locks,
    );

    expect(fn () => $orchestrator->run(new MigrationRequest()))
        ->toThrow(ConcurrencyException::class);

    // El lock del primer destino se liberó; el del segundo nunca se concedió.
    expect($locks->acquiredKeys)->toBe(['oeste', 'este'])
        ->and($locks->releasedKeys)->toContain('oeste')
        ->and($locks->releasedKeys)->not->toContain('este');
});

it('lanza DestinationNotFoundException para destinos no configurados', function () {
    [$orchestrator] = orchestratorWith(
        ['nom_pais' => ['conflict_columns' => ['idpais']]],
        destinationsForOrchestrator(),
        new FakeTableMigrator(),
    );

    expect(fn () => $orchestrator->run(new MigrationRequest(
        requestedDestinations: ['sucursal_norte'],
    )))->toThrow(DestinationNotFoundException::class);
});

it('lanza TableNotFoundException para tablas no configuradas o excluidas', function () {
    config(['data_migration.tables' => ['nom_pais' => ['conflict_columns' => ['idpais']]]]);
    config(['data_migration.excluded' => ['his_tasa']]);

    $orchestrator = new MigrationOrchestrator(
        log: new InMemoryMigrationLogRepository(),
        registry: new FakeDestinationRegistry(destinationsForOrchestrator()),
        tables: new TableConfigLoader(),
        resolver: new PassthroughDependencyResolver(),
        migrator: new FakeTableMigrator(),
        locks: new FakeAdvisoryLockGuard(),
        concurrencyGuard: true,
    );

    expect(fn () => $orchestrator->run(new MigrationRequest(requestedTables: ['no_tabla'])))
        ->toThrow(TableNotFoundException::class)
        ->and(fn () => $orchestrator->run(new MigrationRequest(requestedTables: ['his_tasa'])))
        ->toThrow(TableNotFoundException::class);
});

it('filtra por subconjunto de destinos y tablas solicitadas (RF-09)', function () {
    $migrator = new FakeTableMigrator();

    [$orchestrator] = orchestratorWith(
        [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        ],
        destinationsForOrchestrator(),
        $migrator,
    );

    $report = $orchestrator->run(new MigrationRequest(
        requestedDestinations: ['oeste'],
        requestedTables: ['nom_pais'],
    ));

    expect($report->targets)->toHaveCount(1)
        ->and($report->targets[0]['destination_key'])->toBe('oeste')
        ->and($report->targets[0]['table_results'])->toHaveCount(1)
        ->and($migrator->calls)->toHaveCount(1);
});

it('registra la corrida como failed ante un ciclo de dependencias', function () {
    $log = new InMemoryMigrationLogRepository();

    config(['data_migration.tables' => ['a' => [], 'b' => []]]);

    $orchestrator = new MigrationOrchestrator(
        log: $log,
        registry: new FakeDestinationRegistry(destinationsForOrchestrator()),
        tables: new TableConfigLoader(),
        resolver: new PassthroughDependencyResolver(throwCycle: true),
        migrator: new FakeTableMigrator(),
        locks: new FakeAdvisoryLockGuard(),
        concurrencyGuard: true,
    );

    expect(fn () => $orchestrator->run(new MigrationRequest()))->toThrow(
        App\Exceptions\Migration\DependencyCycleException::class
    );

    expect($log->storage)->toHaveCount(1)
        ->and($log->storage[1]['run']->status)->toBe('failed');
});

it('libera los locks al terminar la corrida', function () {
    $locks = new FakeAdvisoryLockGuard();

    [$orchestrator] = orchestratorWith(
        ['nom_pais' => ['conflict_columns' => ['idpais']]],
        destinationsForOrchestrator(),
        new FakeTableMigrator(),
        $locks,
    );

    $orchestrator->run(new MigrationRequest());

    expect($locks->acquiredKeys)->toBe(['oeste', 'este'])
        ->and($locks->releasedKeys)->toBe(['oeste', 'este']);
});
