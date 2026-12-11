<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\DestinationWriterInterface;
use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\DestinationTableMissingException;
use App\Exceptions\Migration\InvalidConflictTargetException;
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

        // Variante llave natural (omit_columns): ON CONFLICT (columnas no-PK)
        // exige un indice UNIQUE exacto en destino y columnas NOT NULL.
        // Se valida aqui (fail-fast, sin cargar datos) en lugar de dejar que
        // PostgreSQL aborte la tabla a mitad de la transaccion (42P10).
        if ($table->hasOmittedColumns()) {
            $this->assertConflictTargetUsable($table, $destination);
        }
    }

    /**
     * Verifica que las conflict_columns existen, son NOT NULL y cubren un
     * indice UNIQUE no parcial ni de expresion en el destino.
     *
     * @throws InvalidConflictTargetException
     */
    private function assertConflictTargetUsable(TableConfig $table, DestinationConfig $destination): void
    {
        $connection = $this->connection($destination);
        $conflictColumns = array_values($table->conflictColumns);

        $placeholders = implode(', ', array_fill(0, count($conflictColumns), '?'));
        $columnRows = $connection->select(
            "SELECT column_name, is_nullable FROM information_schema.columns
             WHERE table_schema = ? AND table_name = ? AND column_name IN ({$placeholders})",
            [$destination->schema, $table->name, ...$conflictColumns],
        );

        $byName = [];
        foreach ($columnRows as $row) {
            $byName[(string) $row->column_name] = (string) $row->is_nullable;
        }

        $missing = array_values(array_filter(
            $conflictColumns,
            static fn (string $c): bool => ! isset($byName[$c]),
        ));
        if ($missing !== []) {
            throw InvalidConflictTargetException::missingColumns($table->name, $destination->key, $missing);
        }

        $nullable = array_values(array_filter(
            $conflictColumns,
            static fn (string $c): bool => strtoupper($byName[$c]) === 'YES',
        ));
        if ($nullable !== []) {
            throw InvalidConflictTargetException::nullableColumns($table->name, $destination->key, $nullable);
        }

        $uniqueIndexes = $connection->select(
            <<<'SQL'
            SELECT (
                SELECT array_agg(a.attname::text ORDER BY k.ord)
                FROM unnest(i.indkey) WITH ORDINALITY AS k(attnum, ord)
                JOIN pg_attribute a ON a.attrelid = i.indrelid AND a.attnum = k.attnum
            ) AS cols
            FROM pg_index i
            JOIN pg_class c ON c.oid = i.indrelid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = ?
              AND c.relname = ?
              AND i.indisunique
              AND i.indpred IS NULL
              AND i.indexprs IS NULL
            SQL,
            [$destination->schema, $table->name],
        );

        $wanted = $conflictColumns;
        sort($wanted, SORT_STRING);

        foreach ($uniqueIndexes as $index) {
            $cols = self::parsePostgresTextArray($index->cols ?? null);
            if ($cols === null) {
                continue;
            }
            sort($cols, SORT_STRING);
            if ($cols === $wanted) {
                return; // indice UNIQUE exacto encontrado
            }
        }

        throw InvalidConflictTargetException::noUniqueIndex($table->name, $destination->key, $conflictColumns);
    }

    /**
     * Normaliza un text[] de PostgreSQL (array PHP o literal "{a,b}" de PDO).
     *
     * @return list<string>|null
     */
    private static function parsePostgresTextArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $v): string => (string) $v, $value);
        }

        if (! is_string($value) || $value === '' || $value === '{}') {
            return null;
        }

        $inner = trim($value, '{}');
        if ($inner === '') {
            return null;
        }

        // Nombres de columna del esquema (minúsculas, dígitos, guion bajo): sin comillas ni comas internas.
        return array_values(array_filter(array_map(
            static fn (string $v): string => trim($v, '"'),
            explode(',', $inner),
        ), static fn (string $v): bool => $v !== ''));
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
