<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\DestinationConfig;
use App\Exceptions\Migration\DependencyCycleException;
use App\Exceptions\Migration\ScheduledMigrationIncompleteException;
use App\Jobs\RunScheduledMigration;
use App\Repositories\Migration\Fakes\FakeAdvisoryLockGuard;
use App\Repositories\Migration\Fakes\FakeDestinationRegistry;
use App\Repositories\Migration\Fakes\FakeTableMigrator;
use App\Repositories\Migration\Fakes\InMemoryMigrationLogRepository;
use App\Repositories\Migration\Fakes\PassthroughDependencyResolver;
use App\Services\Migration\MigrationOrchestrator;
use App\Support\Migration\TableConfigLoader;
use Illuminate\Support\Facades\Log;
use Psr\Log\LoggerInterface;

/**
 * Orquestador con dobles de prueba (idéntico enfoque a MigrationOrchestratorTest).
 *
 * @return array{0: MigrationOrchestrator, 1: InMemoryMigrationLogRepository}
 */
function scheduledJobOrchestrator(
    array $tables,
    array $destinations,
    FakeTableMigrator $migrator,
    bool $throwCycle = false,
): array {
    config(['data_migration.tables' => $tables, 'data_migration.excluded' => []]);

    $log = new InMemoryMigrationLogRepository();

    $orchestrator = new MigrationOrchestrator(
        log: $log,
        registry: new FakeDestinationRegistry($destinations),
        tables: new TableConfigLoader(),
        resolver: new PassthroughDependencyResolver($throwCycle),
        migrator: $migrator,
        locks: new FakeAdvisoryLockGuard(),
        concurrencyGuard: true,
    );

    return [$orchestrator, $log];
}

/** @return array<string, DestinationConfig> */
function scheduledJobDestinations(): array
{
    return [
        'sucursal_oeste' => DestinationConfig::fromArray('sucursal_oeste', ['database' => 'dm_oeste']),
        'sucursal_este' => DestinationConfig::fromArray('sucursal_este', ['database' => 'dm_este']),
    ];
}

/** Mock del canal de operación del job. */
function fakeDataMigrationLogger(): LoggerInterface
{
    $logger = spy(LoggerInterface::class);
    Log::shouldReceive('channel')->andReturn($logger);

    return $logger;
}

it('define los parámetros de la corrida dentro del job y encola en la cola configurada', function () {
    $job = new RunScheduledMigration();

    expect($job->destinations)->toBe(['sucursal_oeste', 'sucursal_este'])
        ->and($job->tables)->toBeNull()
        ->and($job->trigger)->toBe('schedule:daily-00:00')
        ->and($job->queue)->toBe('data-migration');
});

it('permite sobreescribir los parámetros al despachar manualmente', function () {
    $job = new RunScheduledMigration(
        destinations: ['sucursal_este'],
        tables: ['nom_pais'],
        trigger: 'schedule:prueba',
    );

    expect($job->destinations)->toBe(['sucursal_este'])
        ->and($job->tables)->toBe(['nom_pais'])
        ->and($job->trigger)->toBe('schedule:prueba');
});

it('ejecuta la corrida con el orquestador y persiste triggered_by del schedule', function () {
    [$orchestrator, $log] = scheduledJobOrchestrator(
        [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        ],
        scheduledJobDestinations(),
        new FakeTableMigrator(),
    );
    $logger = fakeDataMigrationLogger();

    $job = new RunScheduledMigration();
    $job->handle($orchestrator);

    $run = $log->storage[1]['run'];

    expect($run->triggered_by)->toBe('schedule:daily-00:00')
        ->and($run->destinations_planned)->toBe(2)
        ->and($run->tables_planned)->toBe(2)
        ->and($run->status)->toBe('completed')
        ->and($log->storage[1]['targets'])->toHaveCount(2);

    $logger->shouldHaveReceived('info')->twice();
});

it('lanza ScheduledMigrationIncompleteException cuando la corrida termina con tablas fallidas', function () {
    $migrator = new FakeTableMigrator();
    $migrator->failOn('sucursal_oeste', 'nom_moneda', 'upsert inyectado fallido');

    [$orchestrator, $log] = scheduledJobOrchestrator(
        [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        ],
        scheduledJobDestinations(),
        $migrator,
    );
    $logger = fakeDataMigrationLogger();

    $job = new RunScheduledMigration();

    expect(fn () => $job->handle($orchestrator))
        ->toThrow(ScheduledMigrationIncompleteException::class);

    // RF-05: la corrida continuó y quedó registrada íntegra en el log de 3 niveles.
    expect($log->storage[1]['run']->status)->toBe('completed_with_errors')
        ->and($log->storage[1]['targets'][1]['target']->tables_failed)->toBe(1);

    $logger->shouldHaveReceived('info')->twice();
});

it('registra y re-lanza las excepciones del orquestador', function () {
    [$orchestrator, $log] = scheduledJobOrchestrator(
        ['nom_pais' => ['conflict_columns' => ['idpais']]],
        scheduledJobDestinations(),
        new FakeTableMigrator(),
        throwCycle: true,
    );
    $logger = fakeDataMigrationLogger();

    $job = new RunScheduledMigration();

    expect(fn () => $job->handle($orchestrator))
        ->toThrow(DependencyCycleException::class);

    expect($log->storage[1]['run']->status)->toBe('failed');

    $logger->shouldHaveReceived('error')->once();
});
