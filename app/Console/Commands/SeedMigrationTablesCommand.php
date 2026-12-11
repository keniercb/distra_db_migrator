<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Siembra el bloque 'tables' de config/data_migration.php desde el catálogo
 * del master (pg_constraint: PKs por tabla, incluidas las compuestas).
 * Próximo paso 3 del diseño (§11.2).
 */
final class SeedMigrationTablesCommand extends Command
{
    protected $signature = 'data-migration:seed-tables
        {--connection= : Conexión master alternativa (default: data_migration.master.connection)}
        {--dry-run : Solo imprime el listado; no modifica el config}';

    protected $description = 'Siembra config/data_migration.php con las tablas con PK del master (pg_constraint)';

    public function handle(DatabaseManager $database): int
    {
        $connectionName = (string) ($this->option('connection') ?: config('data_migration.master.connection'));
        $schema = (string) config('data_migration.master.schema', 'mod_datosmaestros');

        $rows = $database->connection($connectionName)->select(
            <<<'SQL'
            SELECT c.relname AS table_name,
                   a.attname AS column_name
            FROM pg_index i
            JOIN pg_class c ON c.oid = i.indrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = ANY(i.indkey)
            WHERE i.indisprimary
              AND n.nspname = :schema
            ORDER BY c.relname, array_position(i.indkey::int[], a.attnum::int)
            SQL,
            ['schema' => $schema],
        );

        $tables = [];

        foreach ($rows as $row) {
            $tables[(string) $row->table_name][] = (string) $row->column_name;
        }

        if ($tables === []) {
            $this->error("No se encontraron PKs en el esquema '{$schema}' de la conexión '{$connectionName}'.");

            return self::FAILURE;
        }

        ksort($tables, SORT_STRING | SORT_FLAG_CASE);

        $block = [];

        foreach ($tables as $table => $columns) {
            $columnList = implode(', ', array_map(
                static fn (string $c): string => "'{$c}'",
                $columns,
            ));
            $block[] = "        '{$table}' => ['conflict_columns' => [{$columnList}]],".(count($columns) > 1 ? '  // PK compuesta' : '');
        }

        $generated = implode("\n", $block);

        if ($this->option('dry-run')) {
            $this->line($generated);

            return self::SUCCESS;
        }

        $configPath = config_path('data_migration.php');

        if (! is_file($configPath)) {
            $this->error("No existe {$configPath} (no es un proyecto Laravel estándar).");

            return self::FAILURE;
        }

        $current = (string) file_get_contents($configPath);
        $replaced = (string) preg_replace(
            "/'tables' => \[.*?\n    \],/s",
            "'tables' => [\n{$generated}\n    ],",
            $current,
            1,
        );

        if ($replaced === $current) {
            $this->error('No se pudo localizar el bloque \'tables\' del config; revise el formato del archivo.');

            return self::FAILURE;
        }

        file_put_contents($configPath, $replaced);

        $this->info(sprintf('Sembradas %d tablas en %s.', count($tables), $configPath));
        $this->warn('Revise el diff en git: el bloque \'tables\' fue regenerado desde el catálogo del master.');
        $this->warn('Las entradas manuales con omit_columns (variante llave natural) NO se preservan: reaplique cualquier omit_columns que haya perdido.');

        return self::SUCCESS;
    }
}
