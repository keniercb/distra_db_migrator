<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\DependencyResolverInterface;
use App\DataTransferObjects\Migration\TableConfig;
use App\Support\Migration\TopologicalSorter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Resuelve el orden topológico de migración desde el catálogo del master
 * (pg_constraint, FKs internas del esquema: RF-03), combinado con las
 * dependencias manuales depends_on de config (override opcional).
 *
 * Reglas de filtrado (§2.2, §2.3 del diseño):
 *  - Las FK hacia OTROS esquemas se excluyen del orden: precondición de
 *    plataforma, no dependencia migrable (test #7).
 *  - Las AUTORREFERENCIAS (idpadre → misma tabla, 9 árboles §2.3) se ignoran:
 *    con los triggers deshabilitados (RF-08) la carga intra-tabla es libre.
 *  - Los padres fuera del conjunto migrable no imponen orden.
 */
class CatalogDependencyResolver implements DependencyResolverInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TopologicalSorter $sorter = new TopologicalSorter(),
    ) {
    }

    public function resolveOrder(array $tables): array
    {
        $byName = [];

        foreach ($tables as $table) {
            if (! $table instanceof TableConfig) {
                throw new \InvalidArgumentException('resolveOrder() espera una lista de TableConfig.');
            }

            $byName[$table->name] = $table;
        }

        $edges = $this->edgesFromRows($this->fetchForeignKeyRows(), array_keys($byName));

        // Merge con depends_on manual (solo padres presentes en el conjunto).
        foreach ($byName as $name => $table) {
            foreach ($table->dependsOn as $parent) {
                $edges[$name][] = $parent;
            }
        }

        $orderedNames = $this->sorter->sort(array_keys($byName), $edges);

        $ordered = [];

        foreach ($orderedNames as $name) {
            $ordered[] = $byName[$name];
        }

        return $ordered;
    }

    /**
     * Consulta pg_constraint del master: una fila por FK del esquema, con el
     * esquema del padre para distinguir FKs internas de cross-schema.
     *
     * @return list<object{child_table: string, parent_table: string, parent_schema: string}>
     */
    protected function fetchForeignKeyRows(): array
    {
        $schema = (string) config('data_migration.master.schema', 'mod_datosmaestros');

        return $this->masterConnection()->select(
            <<<'SQL'
            SELECT child.relname   AS child_table,
                   parent.relname   AS parent_table,
                   parent_ns.nspname AS parent_schema
            FROM pg_constraint con
            JOIN pg_class child        ON child.oid  = con.conrelid
            JOIN pg_namespace child_ns ON child_ns.oid = child.relnamespace
            JOIN pg_class parent      ON parent.oid = con.confrelid
            JOIN pg_namespace parent_ns ON parent_ns.oid = parent.relnamespace
            WHERE con.contype = 'f'
              AND child_ns.nspname = :schema
            SQL,
            ['schema' => $schema],
        );
    }

    /**
     * Filtra las aristas aplicables al conjunto migrable.
     *
     * @param  list<object{child_table: string, parent_table: string, parent_schema: string}> $rows
     * @param  list<string> $tableNames
     * @return array<string, list<string>> hijo => [padres]
     */
    private function edgesFromRows(array $rows, array $tableNames): array
    {
        $schema = (string) config('data_migration.master.schema', 'mod_datosmaestros');
        $wanted = array_flip($tableNames);
        $edges = [];

        foreach ($rows as $row) {
            $child = (string) $row->child_table;
            $parent = (string) $row->parent_table;

            if ((string) $row->parent_schema !== $schema) {
                continue; // FK cross-schema: precondición de plataforma (§2.2)
            }

            if ($child === $parent) {
                continue; // autorreferencia (árboles, §2.3): carga libre con triggers off
            }

            if (! isset($wanted[$child]) || ! isset($wanted[$parent])) {
                continue; // padre o hijo fuera del conjunto migrable
            }

            $edges[$child][] = $parent;
        }

        return $edges;
    }

    /**
     * Conexión del master.
     */
    protected function masterConnection(): ConnectionInterface
    {
        $connection = (string) config('data_migration.master.connection', 'pgsql_master');

        return $this->database->connection($connection);
    }
}
