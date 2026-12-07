<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\DestinationWriterInterface;
use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\DestinationTableMissingException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Escritura upsert hacia destinos PostgreSQL (patrón Adapter, §4.5):
 *
 *   INSERT INTO schema.tbl (cols) VALUES (...), (...)
 *   ON CONFLICT (conflict_columns) DO UPDATE SET col = EXCLUDED.col
 *   RETURNING (xmax = 0) AS inserted
 *
 * La expresión `(xmax = 0)` distingue insert (true) de update (false) por fila,
 * con lo que el informe reporta rows_inserted y rows_updated por chunk.
 */
final class PostgresDestinationWriter implements DestinationWriterInterface
{
    /** Límite de parámetros por sentencia (PostgreSQL: 65535). */
    private const MAX_BIND_PARAMETERS = 60000;

    private const JSON_TYPES = ['json', 'jsonb'];

    /**
     * Caché de tipos de columna por tabla (para el cast nativo de JSON, §2.4).
     * @var array<string, array<string, string>>
     */
    private array $columnTypes = [];

    public function __construct(
        private readonly DatabaseManager $database,
    ) {
    }

    public function upsertChunk(TableConfig $table, DestinationConfig $destination, array $rows): ChunkStats
    {
        if ($rows === []) {
            return new ChunkStats(rowsInserted: 0, rowsUpdated: 0);
        }

        $columns = array_keys($rows[0]);
        $columnCount = count($columns);

        if ($columnCount === 0) {
            return new ChunkStats(rowsInserted: 0, rowsUpdated: 0);
        }

        $maxRowsPerStatement = max(1, intdiv(self::MAX_BIND_PARAMETERS, $columnCount));
        $inserted = 0;
        $processedRows = 0;

        foreach (array_chunk($rows, $maxRowsPerStatement) as $batch) {
            $returned = $this->connection($destination)->select(
                $this->buildUpsertSql($table, $destination, $columns, $batch),
                $this->collectBindings($columns, $batch),
            );

            foreach ($returned as $row) {
                if (self::isInserted($row->inserted ?? null)) {
                    $inserted++;
                }
            }

            $processedRows += count($batch);
        }

        return new ChunkStats(
            rowsInserted: $inserted,
            rowsUpdated: $processedRows - $inserted,
        );
    }

    public function assertTableExists(TableConfig $table, DestinationConfig $destination): void
    {
        $exists = $this->connection($destination)->selectOne(
            <<<'SQL'
            SELECT 1
            FROM information_schema.tables
            WHERE table_schema = :schema
              AND table_name = :table
              AND table_type = 'BASE TABLE'
            LIMIT 1
            SQL,
            ['schema' => $destination->schema, 'table' => $table->name],
        );

        if ($exists === null) {
            throw DestinationTableMissingException::missing($table->name, $destination->key);
        }
    }

    public function disableTriggers(TableConfig $table, DestinationConfig $destination): void
    {
        $this->connection($destination)->statement(
            sprintf('ALTER TABLE "%s"."%s" DISABLE TRIGGER ALL', $destination->schema, $table->name)
        );
    }

    public function enableTriggers(TableConfig $table, DestinationConfig $destination): void
    {
        $this->connection($destination)->statement(
            sprintf('ALTER TABLE "%s"."%s" ENABLE TRIGGER ALL', $destination->schema, $table->name)
        );
    }

    /**
     * Construye la sentencia upsert del lote (RF-02).
     *
     * @param  list<string>                    $columns
     * @param  list<array<string, mixed>>      $batch
     */
    private function buildUpsertSql(
        TableConfig $table,
        DestinationConfig $destination,
        array $columns,
        array $batch,
    ): string {
        $types = $this->resolveColumnTypes($table, $destination);
        $quotedColumns = array_map(static fn (string $c): string => '"'.$c.'"', $columns);

        $placeholders = [];
        foreach ($columns as $column) {
            $placeholders[] = $this->placeholderFor($column, $types);
        }

        $tuples = [];
        foreach ($batch as $row) {
            $tuples[] = '('.implode(', ', $placeholders).')';
        }

        $conflictColumns = array_map(
            static fn (string $c): string => '"'.$c.'"',
            $table->conflictColumns,
        );

        $updatable = array_filter(
            $columns,
            static fn (string $c): bool => ! in_array($c, $table->conflictColumns, true),
        );

        $conflictAction = $updatable !== []
            ? 'DO UPDATE SET '.implode(', ', array_map(
                static fn (string $c): string => '"'.$c.'" = EXCLUDED."'.$c.'"',
                $updatable,
            ))
            : 'DO NOTHING';

        return sprintf(
            'INSERT INTO "%s"."%s" (%s) VALUES %s ON CONFLICT (%s) %s RETURNING (xmax = 0) AS inserted',
            $destination->schema,
            $table->name,
            implode(', ', $quotedColumns),
            implode(', ', $tuples),
            implode(', ', $conflictColumns),
            $conflictAction,
        );
    }

    /**
     * @param  list<string>               $columns
     * @param  list<array<string, mixed>> $batch
     * @return list<mixed>
     */
    private function collectBindings(array $columns, array $batch): array
    {
        $bindings = [];

        foreach ($batch as $row) {
            foreach ($columns as $column) {
                $bindings[] = $row[$column] ?? null;
            }
        }

        return $bindings;
    }

    /**
     * Placeholder con cast nativo para columnas JSON (json/jsonb), si aplica.
     *
     * @param  array<string, string> $types
     */
    private function placeholderFor(string $column, array $types): string
    {
        $type = $types[$column] ?? '';

        return in_array($type, self::JSON_TYPES, true)
            ? sprintf('CAST(? AS %s)', $type)
            : '?';
    }

    /**
     * Resuelve los tipos de columna de la tabla en el destino (caché por tabla).
     *
     * @return array<string, string>
     */
    private function resolveColumnTypes(TableConfig $table, DestinationConfig $destination): array
    {
        $cacheKey = $destination->key.'.'.$table->name;

        if (isset($this->columnTypes[$cacheKey])) {
            return $this->columnTypes[$cacheKey];
        }

        $types = [];

        $rows = $this->connection($destination)->select(
            <<<'SQL'
            SELECT column_name, data_type
            FROM information_schema.columns
            WHERE table_schema = :schema
              AND table_name = :table
            SQL,
            ['schema' => $destination->schema, 'table' => $table->name],
        );

        foreach ($rows as $row) {
            $types[(string) $row->column_name] = (string) $row->data_type;
        }

        return $this->columnTypes[$cacheKey] = $types;
    }

    /**
     * Normaliza el booleano devuelto por PDO ('t'/'f', true/false, 1/0).
     */
    private static function isInserted(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array($value, ['t', 'true', '1', 1], true);
    }

    private function connection(DestinationConfig $destination): ConnectionInterface
    {
        return $this->database->connection($destination->connectionName());
    }
}
