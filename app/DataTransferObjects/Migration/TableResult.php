<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Resultado de migrar una tabla hacia un destino (nivel 3 del log).
 *
 * Estados: pending | running | ok | failed | skipped.
 */
final class TableResult
{
    public const STATUS_OK = 'ok';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';

    /**
     * @param  list<array<string, mixed>> $events  Avisos/warnings ({level, code, message}).
     */
    public function __construct(
        public string $table,
        public string $status,
        public string $strategy = 'upsert',
        public int $rowsRead = 0,
        public int $rowsInserted = 0,
        public int $rowsUpdated = 0,
        public int $chunksProcessed = 0,
        public ?int $durationMs = null,
        public ?string $errorMessage = null,
        public array $events = [],
        public ?float $startedAt = null,
        public ?float $finishedAt = null,
    ) {
    }

    public static function ok(
        string $table,
        int $rowsRead,
        int $rowsInserted,
        int $rowsUpdated,
        int $chunksProcessed,
        int $durationMs,
        array $events = [],
        string $strategy = 'upsert',
    ): self {
        return new self(
            table: $table,
            status: self::STATUS_OK,
            strategy: $strategy,
            rowsRead: $rowsRead,
            rowsInserted: $rowsInserted,
            rowsUpdated: $rowsUpdated,
            chunksProcessed: $chunksProcessed,
            durationMs: $durationMs,
            events: $events,
            startedAt: null,
            finishedAt: null,
        );
    }

    public static function failed(string $table, string $errorMessage, string $strategy = 'upsert'): self
    {
        return new self(
            table: $table,
            status: self::STATUS_FAILED,
            strategy: $strategy,
            errorMessage: $errorMessage,
        );
    }

    public static function skipped(string $table, string $reason): self
    {
        return new self(
            table: $table,
            status: self::STATUS_SKIPPED,
            errorMessage: $reason,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'table' => $this->table,
            'status' => $this->status,
            'strategy' => $this->strategy,
            'rows_read' => $this->rowsRead,
            'rows_inserted' => $this->rowsInserted,
            'rows_updated' => $this->rowsUpdated,
            'chunks_processed' => $this->chunksProcessed,
            'duration_ms' => $this->durationMs,
            'error_message' => $this->errorMessage,
            'events' => $this->events,
        ];
    }
}
