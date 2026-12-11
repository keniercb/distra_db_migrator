<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\DestinationWriterInterface;
use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\DestinationTableMissingException;
use Throwable;

/**
 * Spy del writer: registra las llamadas y devuelve las estadísticas inyectadas
 * (test #8 del catálogo, §8.1).
 */
final class SpyDestinationWriter implements DestinationWriterInterface
{
    /** @var list<array{table: string, rows: int}> */
    public array $calls = [];

    /** @var list<list<array<string, mixed>>> Filas recibidas en cada upsertChunk (para verificar la depuración de columnas). */
    public array $capturedChunks = [];

    public int $disableTriggerCalls = 0;

    public int $enableTriggerCalls = 0;

    public array $missingTables = [];

    /**
     * @param ChunkStats|list<ChunkStats> $stats Estadística fija o por llamada.
     */
    public function __construct(
        private readonly ChunkStats|array $stats = new ChunkStats(rowsInserted: 0, rowsUpdated: 0),
        private readonly ?Throwable $throwOnUpsert = null,
    ) {
    }

    public function upsertChunk(TableConfig $table, DestinationConfig $destination, array $rows): ChunkStats
    {
        $this->calls[] = ['table' => $table->name, 'rows' => count($rows)];
        $this->capturedChunks[] = $rows;

        if ($this->throwOnUpsert !== null) {
            throw $this->throwOnUpsert;
        }

        if ($this->stats instanceof ChunkStats) {
            return $this->stats;
        }

        return $this->stats[min(count($this->calls) - 1, count($this->stats) - 1)]
            ?? new ChunkStats(rowsInserted: 0, rowsUpdated: 0);
    }

    public function assertTableExists(TableConfig $table, DestinationConfig $destination): void
    {
        if (in_array($table->name, $this->missingTables, true)) {
            throw DestinationTableMissingException::missing($table->name, $destination->key);
        }
    }

    public function disableTriggers(TableConfig $table, DestinationConfig $destination): void
    {
        $this->disableTriggerCalls++;
    }

    public function enableTriggers(TableConfig $table, DestinationConfig $destination): void
    {
        $this->enableTriggerCalls++;
    }
}
