<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Informe consolidado de una corrida (respuesta síncrona del endpoint /run).
 */
final readonly class MigrationReport
{
    /**
     * @param  array{destinations: int, tables_planned: int, tables_ok: int, tables_failed: int, rows_read: int, rows_inserted: int, rows_updated: int} $totals
     * @param  list<array<string, mixed>> $targets
     */
    public function __construct(
        public int $runId,
        public ?string $uuid,
        public string $status,
        public array $totals,
        public array $targets,
        public ?string $startedAt = null,
        public ?string $finishedAt = null,
        public ?int $durationMs = null,
    ) {
    }

    /**
     * @param  list<array<string, mixed>> $targets
     * @param  array{destinations: int, tables_planned: int, tables_ok: int, tables_failed: int, rows_read: int, rows_inserted: int, rows_updated: int} $totals
     */
    public static function fromRun(
        int $runId,
        ?string $uuid,
        string $status,
        array $totals,
        array $targets,
        ?string $startedAt = null,
        ?string $finishedAt = null,
        ?int $durationMs = null,
    ): self {
        return new self($runId, $uuid, $status, $totals, $targets, $startedAt, $finishedAt, $durationMs);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->runId,
            'uuid' => $this->uuid,
            'status' => $this->status,
            'started_at' => $this->startedAt,
            'finished_at' => $this->finishedAt,
            'duration_ms' => $this->durationMs,
            'totals' => $this->totals,
            'targets' => $this->targets,
        ];
    }
}
