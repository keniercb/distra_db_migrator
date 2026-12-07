<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\SourceReaderInterface;
use App\DataTransferObjects\Migration\TableConfig;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Lectura del master PostgreSQL por chunks con keyset pagination (RNF-03:
 * memoria O(chunk) independiente del tamaño de la tabla).
 */
final class PostgresSourceReader implements SourceReaderInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {
    }

    public function readChunks(TableConfig $table, int $chunkSize): \Generator
    {
        $connection = $this->masterConnection();
        $qualified = sprintf('"%s"."%s"',
            (string) config('data_migration.master.schema', 'mod_datosmaestros'),
            $table->name
        );
        $orderCols = implode(', ', array_map(
            static fn (string $c): string => '"'.$c.'"',
            $table->conflictColumns,
        ));

        $lastKey = null;
        $chunkSize = max(1, $chunkSize);

        while (true) {
            if ($lastKey === null) {
                $sql = "SELECT * FROM {$qualified} ORDER BY {$orderCols} LIMIT ?";
                $bindings = [$chunkSize];
            } else {
                $keyPredicate = implode(', ', array_map(
                    static fn (string $c): string => '"'.$c.'"',
                    $table->conflictColumns,
                ));
                $placeholders = implode(', ', array_fill(0, count($table->conflictColumns), '?'));
                $sql = "SELECT * FROM {$qualified}"
                    ." WHERE ({$keyPredicate}) > ({$placeholders})"
                    ." ORDER BY {$orderCols} LIMIT ?";
                $bindings = array_merge($lastKey, [$chunkSize]);
            }

            $rows = $connection->select($sql, $bindings);

            if ($rows === []) {
                return;
            }

            yield array_map(static fn (object $row): array => get_object_vars($row), $rows);

            $lastRow = get_object_vars($rows[count($rows) - 1]);
            $lastKey = array_map(
                static fn (string $c): mixed => $lastRow[$c] ?? null,
                $table->conflictColumns,
            );

            if (count($rows) < $chunkSize) {
                return;
            }
        }
    }

    private function masterConnection(): ConnectionInterface
    {
        $connection = (string) config('data_migration.master.connection', 'pgsql_master');

        return $this->database->connection($connection);
    }
}
