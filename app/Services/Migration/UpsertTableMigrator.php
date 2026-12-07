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

        try {
            $this->writer->assertTableExists($table, $destination);
        } catch (DestinationTableMissingException $exception) {
            // Tabla ausente en el destino: skipped, no failed (§5.2).
            return TableResult::skipped($table->name, $exception->getMessage());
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

                    $total = new ChunkStats(rowsInserted: 0, rowsUpdated: 0);
                    $chunks = 0;

                    foreach ($this->reader->readChunks($table, $this->chunkSize) as $chunk) {
                        if ($chunk === []) {
                            continue;
                        }

                        $total = $total->add($this->writer->upsertChunk($table, $destination, $chunk));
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

            if ($this->syncSequences && $table->hasCompositeKey()) {
                $events[] = [
                    'level' => 'warning',
                    'code' => 'sequence_sync_skipped',
                    'message' => sprintf(
                        'La tabla %s tiene PK compuesta (%s): no hay una única secuencia que realinear.',
                        $table->name,
                        implode(', ', $table->conflictColumns),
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
