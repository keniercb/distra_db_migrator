<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Totales consolidados de una corrida.
 */
final readonly class RunSummary
{
    public function __construct(
        public string $status,
        public int $destinations,
        public int $tablesPlanned,
        public int $tablesOk,
        public int $tablesFailed,
        public int $rowsRead,
        public int $rowsInserted,
        public int $rowsUpdated,
        public int $durationMs,
    ) {
    }

    /** @return array{status: string, destinations: int, tables_planned: int, tables_ok: int, tables_failed: int, rows_read: int, rows_inserted: int, rows_updated: int, duration_ms: int} */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'destinations' => $this->destinations,
            'tables_planned' => $this->tablesPlanned,
            'tables_ok' => $this->tablesOk,
            'tables_failed' => $this->tablesFailed,
            'rows_read' => $this->rowsRead,
            'rows_inserted' => $this->rowsInserted,
            'rows_updated' => $this->rowsUpdated,
            'duration_ms' => $this->durationMs,
        ];
    }
}
