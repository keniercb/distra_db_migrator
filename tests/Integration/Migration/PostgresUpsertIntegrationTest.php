<?php

declare(strict_types=1);

use App\Contracts\Migration\DependencyResolverInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\Repositories\Migration\CatalogDependencyResolver;
use App\Repositories\Migration\PostgresDestinationWriter;
use App\Repositories\Migration\PostgresSequenceSynchronizer;
use App\Repositories\Migration\PostgresSourceReader;
use App\Services\Migration\UpsertTableMigrator;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Pruebas de integración contra PostgreSQL 13 real (docker compose up -d).
 * Fixture: subesquema real extraído del dump (docker/pgsql-init/01-schema.sql):
 * master dm_master sembrado; destino dm_destination vacío.
 *
 * Se auto-saltan si no están definidas INTEGRATION_MASTER_DSN / INTEGRATION_DEST_DSN.
 */

/**
 * DSN "host=…;port=…;dbname=…;user=…;password=…" → array de conexión Laravel.
 */
function parseDsn(string $dsn): array
{
    $parts = [];

    foreach (explode(';', $dsn) as $pair) {
        if (! str_contains($pair, '=')) {
            continue;
        }

        [$key, $value] = explode('=', $pair, 2);
        $parts[trim($key)] = trim($value);
    }

    return [
        'driver' => 'pgsql',
        'host' => $parts['host'] ?? '127.0.0.1',
        'port' => (int) ($parts['port'] ?? 5432),
        'database' => $parts['dbname'] ?? $parts['database'] ?? 'postgres',
        'username' => $parts['user'] ?? 'postgres',
        'password' => $parts['password'] ?? '',
        'charset' => 'utf8',
        'search_path' => 'mod_datosmaestros,public',
        'sslmode' => 'prefer',
    ];
}

function integrationMasterConfig(): array
{
    return parseDsn((string) env('INTEGRATION_MASTER_DSN'));
}

function integrationDestinationConfig(): array
{
    return parseDsn((string) env('INTEGRATION_DEST_DSN'));
}

function localDestination(): DestinationConfig
{
    $config = integrationDestinationConfig();

    return DestinationConfig::fromArray('local', [
        'enabled' => true,
        'driver' => 'pgsql',
        'host' => $config['host'],
        'port' => $config['port'],
        'database' => $config['database'],
        'username' => $config['username'],
        'password' => $config['password'],
        'schema' => 'mod_datosmaestros',
    ]);
}

beforeEach(function () {
    if (! env('INTEGRATION_MASTER_DSN') || ! env('INTEGRATION_DEST_DSN')) {
        $this->markTestSkipped('Requiere docker compose up -d (postgres:13): define INTEGRATION_MASTER_DSN e INTEGRATION_DEST_DSN.');
    }

    config(['database.connections.pgsql_master' => integrationMasterConfig()]);
    config(['database.connections.dm_destination_local' => integrationDestinationConfig()]);

    resetDestination();
});

/**
 * Limpia el destino y restaura las secuencias del fixture entre pruebas.
 */
function resetDestination(): void
{
    $connection = app('db')->connection('dm_destination_local');

    $connection->statement(
        'TRUNCATE mod_datosmaestros.nom_pais, mod_datosmaestros.nom_moneda,
         mod_datosmaestros.nom_subsistema, mod_datosmaestros.nom_marca,
         mod_datosmaestros.nom_naturaleza, mod_datosmaestros.dat_marcanaturaleza,
         mod_datosmaestros.dat_monedaentidad CASCADE'
    );

    $connection->selectOne('SELECT setval(\'"mod_datosmaestros".sec_idpais_seq\', 1, false)');
    $connection->selectOne('SELECT setval(\'"mod_datosmaestros".sec_nommoneda_seq\', 9900000000, false)');
    $connection->selectOne('SELECT setval(\'"mod_datosmaestros".sec_nommarca_seq\', 1000295, false)');
    $connection->selectOne('SELECT setval(\'"mod_datosmaestros".sec_naturaleza_seq\', 1000000, false)');
    $connection->selectOne('SELECT setval(\'"mod_datosmaestros".sec_datmoneda_seq\', 1, false)');
}

function realMigrator(): UpsertTableMigrator
{
    $database = app(DatabaseManager::class);

    return new UpsertTableMigrator(
        reader: new PostgresSourceReader($database),
        writer: new PostgresDestinationWriter($database),
        sequences: new PostgresSequenceSynchronizer($database),
        chunkSize: 500,
        syncSequences: true,
        disableTriggers: true,
        statementTimeoutMs: 300000,
        strategy: 'upsert',
        database: $database,
    );
}

it('aplica el upsert real con PK simple e informa insert/update', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);

    $result = realMigrator()->migrate($table, localDestination());

    $count = app('db')->connection('dm_destination_local')->scalar(
        'SELECT COUNT(*) FROM mod_datosmaestros.nom_pais'
    );

    expect($result->status)->toBe('ok')
        ->and($result->rowsRead)->toBe(3)
        ->and($result->rowsInserted)->toBe(3)
        ->and($result->rowsUpdated)->toBe(0)
        ->and((int) $count)->toBe(3);
});

it('es idempotente: re-ejecutar produce el mismo estado final (RF-10)', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);
    $migrator = realMigrator();
    $destination = localDestination();

    $first = $migrator->migrate($table, $destination);
    $second = $migrator->migrate($table, $destination);

    $count = app('db')->connection('dm_destination_local')->scalar(
        'SELECT COUNT(*) FROM mod_datosmaestros.nom_pais'
    );

    expect($first->rowsInserted)->toBe(3)
        ->and($second->rowsInserted)->toBe(0)
        ->and($second->rowsUpdated)->toBe(3)
        ->and((int) $count)->toBe(3); // sin duplicados
});

it('soporta conflict target compuesto (idmarca, idnaturaleza)', function () {
    $table = TableConfig::fromArray('dat_marcanaturaleza', [
        'conflict_columns' => ['idmarca', 'idnaturaleza'],
    ]);

    $result = realMigrator()->migrate($table, localDestination());

    $rows = app('db')->connection('dm_destination_local')->select(
        'SELECT idmarca, idnaturaleza FROM mod_datosmaestros.dat_marcanaturaleza ORDER BY 1, 2'
    );

    expect($result->status)->toBe('ok')
        ->and($result->rowsInserted)->toBe(3)
        ->and(count($rows))->toBe(3)
        ->and($rows[0]->idmarca)->toBe('1000295')
        ->and($rows[0]->idnaturaleza)->toBe('1000001')
        ->and($result->events[0]['code'])->toBe('sequence_sync_skipped'); // PK compuesta: aviso
});

it('realinea la secuencia al max(pk) tras el upsert (RF-07)', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);

    realMigrator()->migrate($table, localDestination());

    $next = app('db')->connection('dm_destination_local')->scalar(
        'SELECT nextval(\'"mod_datosmaestros".sec_idpais_seq\')'
    );

    expect((int) $next)->toBe(4); // max(idpais) = 3 → la app destino no colisiona
});

it('deshabilita triggers durante la carga y los restaura (RF-08)', function () {
    $table = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);

    // La migración no puede fallar por el trigger de prueba (RAISE EXCEPTION)
    // si este fue deshabilitado dentro de la transacción.
    $result = realMigrator()->migrate($table, localDestination());

    expect($result->status)->toBe('ok');

    // Tras la corrida, el trigger sigue activo: un INSERT manual falla.
    $insertFailed = false;

    try {
        app('db')->connection('dm_destination_local')->statement(
            'INSERT INTO mod_datosmaestros.nom_pais ("idpais","nombrepais","codigopais","siglas","fechainicio")
             VALUES (99, \'Prueba\', \'PBA\', \'PB\', \'2026-01-01\')'
        );
    } catch (Throwable $e) {
        $insertFailed = str_contains($e->getMessage(), 'los triggers deben estar deshabilitados');
    }

    expect($insertFailed)->toBeTrue();
});

/**
 * Siembra una fila local en el destino (con triggers off: el trigger de
 * prueba de nom_pais hace RAISE en INSERT si está activo).
 */
function seedDestinationCountry(int $id, string $code, string $name): void
{
    $connection = app('db')->connection('dm_destination_local');
    $connection->statement('ALTER TABLE "mod_datosmaestros"."nom_pais" DISABLE TRIGGER ALL');
    $connection->statement(
        'INSERT INTO "mod_datosmaestros"."nom_pais" ("idpais","nombrepais","codigopais","siglas") VALUES (?, ?, ?, ?)',
        [$id, $name, $code, substr($code, 0, 2)],
    );
    $connection->statement('ALTER TABLE "mod_datosmaestros"."nom_pais" ENABLE TRIGGER ALL');
}

/**
 * Variante llave natural: conflict por codigopais y columns omitidas (idpais).
 */
function naturalKeyCountryTable(): TableConfig
{
    return TableConfig::fromArray('nom_pais', [
        'conflict_columns' => ['codigopais'],
        'omit_columns' => ['idpais'],
    ]);
}

it('variante sin id: inserta filas nuevas sin colisionar con ids ya ocupados en destino', function () {
    // Destino ya tiene idpais=1 (MEX local). El master trae Cuba con idpais=1:
    // en modo clásico colisionaría por PK; omitiendo el id, Cuba entra con id
    // generado por la secuencia destino y la fila MEX local se actualiza por
    // codigopais conservando su id.
    seedDestinationCountry(1, 'MEX', 'Mexico local');

    $result = realMigrator()->migrate(naturalKeyCountryTable(), localDestination());

    $rows = app('db')->connection('dm_destination_local')->select(
        'SELECT "idpais", "nombrepais", "codigopais" FROM "mod_datosmaestros"."nom_pais" ORDER BY "codigopais"'
    );
    $byCode = [];
    foreach ($rows as $row) {
        $byCode[$row->codigopais] = $row;
    }

    expect($result->status)->toBe('ok')
        ->and($result->rowsRead)->toBe(3)
        ->and($result->rowsInserted)->toBe(2)   // CUB y ESP nuevas
        ->and($result->rowsUpdated)->toBe(1)    // MEX existente
        ->and(count($rows))->toBe(3)
        ->and((int) $byCode['MEX']->idpais)->toBe(1)        // id destino preservado
        ->and($byCode['MEX']->nombrepais)->toBe('Mexico')   // actualizado desde el master
        ->and((int) $byCode['CUB']->idpais)->not->toBe(1);  // generado por la secuencia, sin colisión
});

it('variante sin id: la actualización conserva el id destino de la fila existente', function () {
    seedDestinationCountry(99, 'CUB', 'Cuba vieja');

    $result = realMigrator()->migrate(naturalKeyCountryTable(), localDestination());

    $cuba = app('db')->connection('dm_destination_local')->selectOne(
        'SELECT "idpais", "nombrepais" FROM "mod_datosmaestros"."nom_pais" WHERE "codigopais" = ?',
        ['CUB'],
    );

    expect($result->status)->toBe('ok')
        ->and($result->rowsInserted)->toBe(2)
        ->and($result->rowsUpdated)->toBe(1)
        ->and((int) $cuba->idpais)->toBe(99)          // el id del master (1) no viaja
        ->and($cuba->nombrepais)->toBe('Cuba');
});

it('variante sin id: sin indice UNIQUE sobre el conflict target la tabla falla sin cargar datos', function () {
    // nom_moneda no tiene UNIQUE sobre codigoiso: fail-fast claro en vez de
    // dejar que PostgreSQL aborte la transacción (42P10) a mitad de la carga.
    $table = TableConfig::fromArray('nom_moneda', [
        'conflict_columns' => ['codigoiso'],
        'omit_columns' => ['idmoneda'],
    ]);

    $result = realMigrator()->migrate($table, localDestination());

    $count = app('db')->connection('dm_destination_local')->scalar(
        'SELECT COUNT(*) FROM "mod_datosmaestros"."nom_moneda"'
    );

    expect($result->status)->toBe('failed')
        ->and($result->errorMessage)->toContain('UNIQUE')
        ->and($result->errorMessage)->toContain('codigoiso')
        ->and((int) $count)->toBe(0);
});

it('ordena topológicamente desde pg_constraint real del master (RF-03)', function () {
    $tables = [
        'nom_pais' => ['conflict_columns' => ['idpais']],
        'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        'nom_subsistema' => ['conflict_columns' => ['idsubsistema']],
        'nom_marca' => ['conflict_columns' => ['idmarca']],
        'nom_naturaleza' => ['conflict_columns' => ['idnaturaleza']],
        'dat_marcanaturaleza' => ['conflict_columns' => ['idmarca', 'idnaturaleza']],
        'dat_monedaentidad' => ['conflict_columns' => ['idmonedaentidad']],
    ];

    $resolver = new CatalogDependencyResolver(app(DatabaseManager::class));

    $order = array_map(
        fn (TableConfig $t): string => $t->name,
        $resolver->resolveOrder(array_map(
            fn (string $name, array $config): TableConfig => TableConfig::fromArray($name, $config),
            array_keys($tables),
            $tables,
        )),
    );

    $position = array_flip($order);

    // FK interna: nom_pais antes que nom_moneda antes que dat_monedaentidad.
    expect($position['nom_pais'])->toBeLessThan($position['nom_moneda'])
        ->and($position['nom_moneda'])->toBeLessThan($position['dat_monedaentidad'])
        // FK compuesta: nom_marca y nom_naturaleza antes que dat_marcanaturaleza.
        ->and($position['nom_marca'])->toBeLessThan($position['dat_marcanaturaleza'])
        ->and($position['nom_naturaleza'])->toBeLessThan($position['dat_marcanaturaleza'])
        // Cross-schema (mod_estructuracomp.nom_filaestruc) no genera dependencia de orden.
        ->and($position['dat_monedaentidad'])->toBeGreaterThan(0)
        // La autorreferencia de nom_naturaleza (idpadre) no provoca ciclo.
        ->and(count($order))->toBe(7);
});

it('POST /run end-to-end: corre la migración real y devuelve el informe (RF-01, RF-02, RF-06)', function () {
    $destination = localDestination();

    config([
        'data_migration.master.connection' => 'pgsql_master',
        'data_migration.destinations' => [
            'local' => [
                'enabled' => true, 'driver' => 'pgsql',
                'host' => $destination->host, 'port' => $destination->port,
                'database' => $destination->database, 'username' => $destination->username,
                'password' => $destination->password, 'schema' => 'mod_datosmaestros',
            ],
        ],
        'data_migration.tables' => [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
            'nom_subsistema' => ['conflict_columns' => ['idsubsistema']],
            'nom_marca' => ['conflict_columns' => ['idmarca']],
            'nom_naturaleza' => ['conflict_columns' => ['idnaturaleza']],
            'dat_marcanaturaleza' => ['conflict_columns' => ['idmarca', 'idnaturaleza']],
            'dat_monedaentidad' => ['conflict_columns' => ['idmonedaentidad']],
        ],
    ]);

    $response = $this->postJson('/api/v1/datamigrations/run', [
        'destinations' => ['local'],
        'tables' => [
            'nom_pais', 'nom_moneda', 'nom_subsistema', 'nom_marca',
            'nom_naturaleza', 'dat_marcanaturaleza', 'dat_monedaentidad',
        ],
    ]);

    $response->assertOk();

    expect($response->json('data.status'))->toBe('completed')
        ->and($response->json('data.totals.tables_ok'))->toBe(7)
        ->and($response->json('data.totals.tables_failed'))->toBe(0)
        ->and($response->json('data.totals.rows_inserted'))->toBe(16)
        ->and($response->json('data.totals.rows_read'))->toBe(16)
        // Informe: resultados ordenados alfabéticamente por tabla.
        ->and($response->json('data.targets.0.table_results.0.table'))->toBe('dat_marcanaturaleza');

    // El log queda consultable en 3 niveles (RF-06); el detalle refleja el
    // ORDEN TOPOLOGICO real de la migración (RF-03): nom_marca y nom_naturaleza
    // migraron antes que sus hijas.
    $runId = $response->json('data.id');

    $this->getJson("/api/v1/datamigrations/{$runId}")
        ->assertOk()
        ->assertJsonPath('data.targets.0.destination_key', 'local')
        ->assertJsonPath('data.targets.0.tables_ok', 7)
        ->assertJsonPath('data.targets.0.table_results.0.table', 'nom_marca')
        ->assertJsonPath('data.targets.0.table_results.0.status', 'ok');

    // Idempotencia: la segunda corrida no inserta nada nuevo.
    $second = $this->postJson('/api/v1/datamigrations/run', [
        'destinations' => ['local'],
        'tables' => ['nom_pais'],
    ]);

    $second->assertOk();

    expect($second->json('data.totals.rows_inserted'))->toBe(0)
        ->and($second->json('data.totals.rows_updated'))->toBe(3);
});
