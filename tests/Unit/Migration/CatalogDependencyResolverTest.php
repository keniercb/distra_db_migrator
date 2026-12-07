<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\DependencyCycleException;
use App\Repositories\Migration\CatalogDependencyResolver;

/**
 * El catálogo se fakea sobrescribiendo fetchForeignKeyRows() (las aristas
 * provienen de pg_constraint del master; tests 5, 6 y 7 del catálogo §8.1).
 */
function resolverWithRows(array $rows): CatalogDependencyResolver
{
    return new class ($rows, app('db')) extends CatalogDependencyResolver {
        /**
         * @param list<array{child_table: string, parent_table: string, parent_schema: string}> $rows
         */
        public function __construct(
            private readonly array $rows,
            Illuminate\Database\DatabaseManager $database,
        ) {
            parent::__construct($database);
        }

        protected function fetchForeignKeyRows(): array
        {
            return $this->rows;
        }
    };
}

it('ordena topológicamente desde las FK del catálogo: nom_pais antes que nom_moneda', function () {
    $resolver = resolverWithRows([
        ['child_table' => 'nom_moneda', 'parent_table' => 'nom_pais', 'parent_schema' => 'mod_datosmaestros'],
        ['child_table' => 'dat_monedaentidad', 'parent_table' => 'nom_moneda', 'parent_schema' => 'mod_datosmaestros'],
    ]);

    $tables = [
        TableConfig::fromArray('nom_moneda', ['conflict_columns' => ['idmoneda']]),
        TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]),
        TableConfig::fromArray('dat_monedaentidad', ['conflict_columns' => ['idmonedaentidad']]),
    ];

    $order = array_map(fn (TableConfig $t): string => $t->name, $resolver->resolveOrder($tables));

    expect($order)->toBe(['nom_pais', 'nom_moneda', 'dat_monedaentidad']);
});

it('detecta ciclos y lanza DependencyCycleException', function () {
    $resolver = resolverWithRows([
        ['child_table' => 'a', 'parent_table' => 'b', 'parent_schema' => 'mod_datosmaestros'],
        ['child_table' => 'b', 'parent_table' => 'a', 'parent_schema' => 'mod_datosmaestros'],
    ]);

    $tables = [
        TableConfig::fromArray('a', []),
        TableConfig::fromArray('b', []),
    ];

    expect(fn () => $resolver->resolveOrder($tables))
        ->toThrow(DependencyCycleException::class);
});

it('excluye del orden las FK hacia otros esquemas', function () {
    $resolver = resolverWithRows([
        // FK interna: sí ordena
        ['child_table' => 'nom_moneda', 'parent_table' => 'nom_pais', 'parent_schema' => 'mod_datosmaestros'],
        // FK cross-schema (§2.2): NO ordena
        ['child_table' => 'dat_monedaentidad', 'parent_table' => 'nom_filaestruc', 'parent_schema' => 'mod_estructuracomp'],
    ]);

    $tables = [
        TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]),
        TableConfig::fromArray('nom_moneda', ['conflict_columns' => ['idmoneda']]),
        TableConfig::fromArray('dat_monedaentidad', ['conflict_columns' => ['idmonedaentidad']]),
    ];

    $order = array_map(fn (TableConfig $t): string => $t->name, $resolver->resolveOrder($tables));

    expect($order)->toBe(['dat_monedaentidad', 'nom_pais', 'nom_moneda']);
});

it('excluye padres fuera del conjunto migrable e ignora autorreferencias', function () {
    $resolver = resolverWithRows([
        // autorreferencia (nom_naturaleza.idpadre) y padre externo: ninguno ordena
        ['child_table' => 'nom_naturaleza', 'parent_table' => 'nom_naturaleza', 'parent_schema' => 'mod_datosmaestros'],
        ['child_table' => 'dat_formato', 'parent_table' => 'conf_entidad', 'parent_schema' => 'mod_datosmaestros'],
    ]);

    $tables = [
        TableConfig::fromArray('nom_naturaleza', ['conflict_columns' => ['idnaturaleza']]),
        TableConfig::fromArray('dat_formato', ['conflict_columns' => ['idformato']]),
    ];

    $order = array_map(fn (TableConfig $t): string => $t->name, $resolver->resolveOrder($tables));

    expect($order)->toBe(['dat_formato', 'nom_naturaleza']);
});

it('mergea depends_on manual con las FK del catálogo', function () {
    $resolver = resolverWithRows([
        ['child_table' => 'dat_monedaentidad', 'parent_table' => 'nom_moneda', 'parent_schema' => 'mod_datosmaestros'],
    ]);

    $tables = [
        TableConfig::fromArray('nom_moneda', ['conflict_columns' => ['idmoneda'], 'depends_on' => ['nom_pais']]),
        TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]),
        TableConfig::fromArray('dat_monedaentidad', ['conflict_columns' => ['idmonedaentidad']]),
    ];

    $order = array_map(fn (TableConfig $t): string => $t->name, $resolver->resolveOrder($tables));

    expect($order)->toBe(['nom_pais', 'nom_moneda', 'dat_monedaentidad']);
});
