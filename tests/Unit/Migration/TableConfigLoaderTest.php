<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\TableNotFoundException;
use App\Support\Migration\TableConfigLoader;

it('carga todas las tablas configuradas en el orden del config', function () {
    config([
        'data_migration.tables' => [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda'], 'depends_on' => ['nom_pais']],
        ],
        'data_migration.excluded' => [],
    ]);

    $tables = (new TableConfigLoader())->load(null);

    expect(array_keys($tables))->toBe(['nom_pais', 'nom_moneda'])
        ->and($tables['nom_moneda'])->toBeInstanceOf(TableConfig::class)
        ->and($tables['nom_moneda']->dependsOn)->toBe(['nom_pais']);
});

it('carga omit_columns (columnas que no viajan al destino)', function () {
    config([
        'data_migration.tables' => [
            'nom_pais' => [
                'conflict_columns' => ['codigopais'],
                'omit_columns' => ['idpais'],
            ],
        ],
        'data_migration.excluded' => [],
    ]);

    $tables = (new TableConfigLoader())->all();

    expect($tables['nom_pais'])->toBeInstanceOf(TableConfig::class)
        ->and($tables['nom_pais']->conflictColumns)->toBe(['codigopais'])
        ->and($tables['nom_pais']->omitColumns)->toBe(['idpais'])
        ->and($tables['nom_pais']->hasOmittedColumns())->toBeTrue()
        ->and($tables['nom_pais']->toArray()['omit_columns'])->toBe(['idpais'])
        // En modo omit, la secuencia a realinear es la de la columna omitida (la PK destino), no la del conflict.
        ->and($tables['nom_pais']->sequenceColumns())->toBe(['idpais']);
});

it('excluye del listado las tablas sin PK (RF-12)', function () {
    config([
        'data_migration.tables' => [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'his_tasa' => [],
        ],
        'data_migration.excluded' => ['his_tasa'],
    ]);

    expect(array_keys((new TableConfigLoader())->all()))->toBe(['nom_pais']);
});

it('carga el subconjunto solicitado y lanza para tablas desconocidas o excluidas', function () {
    config([
        'data_migration.tables' => [
            'nom_pais' => ['conflict_columns' => ['idpais']],
            'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        ],
        'data_migration.excluded' => ['his_tasa'],
    ]);

    $loader = new TableConfigLoader();

    $subset = $loader->load(['nom_moneda']);

    expect(array_keys($subset))->toBe(['nom_moneda'])
        ->and(fn () => $loader->load(['no_configurada']))->toThrow(TableNotFoundException::class)
        ->and(fn () => $loader->load(['his_tasa']))->toThrow(TableNotFoundException::class);
});
