<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Contracts\Migration\DestinationWriterInterface;
use App\Contracts\Migration\SequenceSynchronizerInterface;
use App\Contracts\Migration\SourceReaderInterface;
use App\Contracts\Migration\TableMigratorInterface;
use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\DataTransferObjects\Migration\TableResult;
use App\Exceptions\Migration\DestinationTableMissingException;
use App\Exceptions\Migration\InvalidConflictTargetException;
use Illuminate\Database\DatabaseManager;

/**
 * Estrategia de migración por tabla: upsert con transacción (Strategy, §4.5).
 *
 * Algoritmo (§4.3): assertTableExists → transacción destino: SET LOCAL
 * statement_timeout → disable triggers → upsert por chunks (generadores) →
 * setval de la secuencia → enable triggers → commit. El fallo de cualquier
 * paso hace rollback de la tabla (DDL transaccional: los triggers quedan
 * como estaban) y devuelve TableResult::failed (RF-05, RNF-05).
 *
 * El DatabaseManager es opcional: ausente, la lógica se ejecuta sin la
 * envoltura de transacción (lo usan los tests unitarios con fakes, §8.2).
 *
 * Variante llave natural (TableConfig::omitColumns): el ON CONFLICT apunta a
 * una llave UNIQUE no-PK y las columnas omitidas (el id del master) no viajan
 * en el INSERT: las genera la secuencia del destino, pre-sincronizada antes
 * del bucle para que ningún nextval colisione con ids ya creados en destino.
 */
final class UpsertTableMigrator implements TableMigratorInterface
{
    public function __construct(
        private readonly SourceReaderInterface $reader,
        private readonly DestinationWriterInterface $writer,
        private readonly SequenceSynchronizerInterface $sequences,
        private readonly int $chunkSize = 500,
        private readonly bool $syncSequences = true,
        private readonly bool $disableTriggers = true,
        private readonly int $statementTimeoutMs = 300000,
        private readonly string $strategy = 'upsert',
        private readonly ?DatabaseManager $database = null,
    ) {
    }

    public function migrate(TableConfig $table, DestinationConfig $destination): TableResult
    {
        $startedAt = hrtime(true);

        $configError = $this->validateTableConfig($table);
        if ($configError !== null) {
            return TableResult::failed($table->name, $configError, $this->strategy);
        }

        try {
            $this->writer->assertTableExists($table, $destination);
        } catch (DestinationTableMissingException $exception) {
            // Tabla ausente en el destino: skipped, no failed (§5.2).
            return TableResult::skipped($table->name, $exception->getMessage());
        } catch (InvalidConflictTargetException $exception) {
            // Conflict target no utilizable (sin UNIQUE exacto o nullable): failed, sin cargar datos.
            return TableResult::failed($table->name, $exception->getMessage(), $this->strategy);
        }

        $events = [];

        try {
            $stats = $this->runInTransaction(
                $destination->connectionName(),
                function () use ($table, $destination, &$events): array {
                    if ($this->database !== null && $this->statementTimeoutMs > 0) {
                        $this->database->connection($destination->connectionName())
                            ->statement(sprintf('SET LOCAL statement_timeout = %d', $this->statementTimeoutMs));
                    }

                    if ($this->disableTriggers) {
                        $this->writer->disableTriggers($table, $destination);
                    }

                    if ($this->syncSequences && $table->hasOmittedColumns()) {
                        // Pre-sync: el id omitido lo genera la secuencia destino por
                        // cada insert. Si en destino se insertaron filas a mano con
                        // ids explícitos, la secuencia puede ir por debajo del
                        // max(pk) y el primer nextval colisionaría por PK (un
                        // ON CONFLICT sobre la llave natural no lo captura).
                        // setval no es transaccional: un rollback dejaría huecos, sin daño.
                        $this->sequences->synchronize($table, $destination);
                    }

                    $total = new ChunkStats(rowsInserted: 0, rowsUpdated: 0);
                    $chunks = 0;

                    foreach ($this->reader->readChunks($table, $this->chunkSize) as $chunk) {
                        if ($chunk === []) {
                            continue;
                        }

                        $total = $total->add($this->writer->upsertChunk($table, $destination, $this->stripOmittedColumns($table, $chunk)));
                        $chunks++;
                    }

                    if ($this->syncSequences) {
                        $this->sequences->synchronize($table, $destination);
                    }

                    if ($this->disableTriggers) {
                        $this->writer->enableTriggers($table, $destination);
                    }

                    return [$total, $chunks];
                },
            );

            /** @var array{0: ChunkStats, 1: int} $stats */
            [$chunkTotals, $chunks] = $stats;

            if ($this->syncSequences && $table->sequenceColumns() === []) {
                $events[] = [
                    'level' => 'warning',
                    'code' => 'sequence_sync_skipped',
                    'message' => sprintf(
                        'La tabla %s no tiene una única columna de secuencia que realinear (conflict_columns: %s; omit_columns: %s).',
                        $table->name,
                        implode(', ', $table->conflictColumns) ?: '(sin conflict_columns)',
                        implode(', ', $table->omitColumns) ?: '(ninguna)',
                    ),
                ];
            }

            return TableResult::ok(
                table: $table->name,
                rowsRead: $chunkTotals->rowsRead(),
                rowsInserted: $chunkTotals->rowsInserted,
                rowsUpdated: $chunkTotals->rowsUpdated,
                chunksProcessed: $chunks,
                durationMs: (int) round((hrtime(true) - $startedAt) / 1e6),
                events: $events,
                strategy: $this->strategy,
            );
        } catch (\Throwable $exception) {
            // Rollback de la tabla (transacción abortada) y registro del error.
            return TableResult::failed($table->name, $exception->getMessage(), $this->strategy);
        }
    }

    /**
     * Errores de configuración declarativa detectables sin tocar la BD
     * (la tabla queda failed; la corrida continúa, RF-05).
     */
    private function validateTableConfig(TableConfig $table): ?string
    {
        if ($table->conflictColumns === []) {
            return sprintf(
                "La tabla %s no declara conflict_columns: sin ellas no hay ON CONFLICT posible.",
                $table->name,
            );
        }

        $overlap = array_values(array_intersect($table->omitColumns, $table->conflictColumns));
        if ($overlap !== []) {
            return sprintf(
                'Configuración inválida de la tabla %s: omit_columns (%s) no puede intersectar conflict_columns (%s); '
                .'una columna omitida no viaja al destino y por tanto no puede ser destino del ON CONFLICT.',
                $table->name,
                implode(', ', $table->omitColumns),
                implode(', ', $table->conflictColumns),
            );
        }

        return null;
    }

    /**
     * Retira del chunk las columnas omit_columns (variante llave natural):
     * no aparecen ni en el INSERT ni en el SET del DO UPDATE; el destino las
     * genera con su DEFAULT/secuencia. Falla si una columna omitida no viene
     * en las filas leídas (typo de config: omitir sería un no-op silencioso).
     *
     * @param  list<array<string, mixed>>  $chunk
     * @return list<array<string, mixed>>
     */
    private function stripOmittedColumns(TableConfig $table, array $chunk): array
    {
        if (! $table->hasOmittedColumns() || $chunk === []) {
            return $chunk;
        }

        $missing = array_values(array_filter(
            $table->omitColumns,
            static fn (string $c): bool => ! array_key_exists($c, $chunk[0]),
        ));
        if ($missing !== []) {
            throw new \RuntimeException(sprintf(
                'La tabla %s declara omit_columns (%s) pero las filas del master no traen esas columnas (%s se esperaba en %s).',
                $table->name,
                implode(', ', $table->omitColumns),
                implode(', ', $missing),
                implode(', ', array_keys($chunk[0])),
            ));
        }

        return array_map(static function (array $row) use ($table): array {
            foreach ($table->omitColumns as $column) {
                unset($row[$column]);
            }

            return $row;
        }, $chunk);
    }

    /**
     * Envuelve la carga en una transacción del destino si hay DatabaseManager.
     *
     * @param  callable(): mixed $callback
     */
    private function runInTransaction(string $connectionName, callable $callback): mixed
    {
        if ($this->database === null) {
            return $callback();
        }

        return $this->database->connection($connectionName)->transaction($callback);
    }
}
