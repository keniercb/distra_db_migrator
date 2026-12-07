<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Resumen de un destino dentro de la corrida (nivel 2 del log).
 */
final class TargetSummary
{
    /**
     * @param  list<TableResult> $tableResults
     */
    public function __construct(
        public string $destinationKey,
        public string $status,
        public int $tablesOk = 0,
        public int $tablesFailed = 0,
        public int $rowsRead = 0,
        public int $rowsInserted = 0,
        public int $rowsUpdated = 0,
        public ?int $durationMs = null,
        public ?string $errorMessage = null,
        public array $tableResults = [],
    ) {
    }

    /**
     * Acumula un resultado de tabla al resumen del destino.
     */
    public function push(TableResult $result): self
    {
        $clone = clone $this;
        $clone->tableResults[] = $result;

        if ($result->status === TableResult::STATUS_OK) {
            $clone->tablesOk++;
        } elseif ($result->status === TableResult::STATUS_FAILED) {
            $clone->tablesFailed++;
        }

        $clone->rowsRead += $result->rowsRead;
        $clone->rowsInserted += $result->rowsInserted;
        $clone->rowsUpdated += $result->rowsUpdated;

        return $clone;
    }

    /**
     * Registra el error global del destino (p. ej. fallo de conectividad).
     */
    public function withErrors(string $message): self
    {
        $clone = clone $this;
        $clone->errorMessage = $message;

        return $clone;
    }

    /**
     * Fija la duración del destino.
     */
    public function withDuration(int $durationMs): self
    {
        $clone = clone $this;
        $clone->durationMs = $durationMs;

        return $clone;
    }

    /**
     * Fija el estado del destino a partir de sus resultados (§5.2).
     */
    public function withStatus(): self
    {
        $clone = clone $this;
        $clone->status = $this->resolveStatus();

        return $clone;
    }

    /**
     * Estado del destino según sus tablas (RF-05: fallo parcial no aborta la corrida).
     */
    public function resolveStatus(): string
    {
        if ($this->errorMessage !== null && $this->tablesOk === 0 && $this->tablesFailed === 0) {
            return 'failed';
        }

        if ($this->tablesFailed === 0 && ($this->tablesOk > 0 || count($this->tableResults) === 0)) {
            return 'completed';
        }

        return $this->tablesOk > 0 ? 'completed_with_errors' : 'failed';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'destination_key' => $this->destinationKey,
            'status' => $this->status,
            'tables_ok' => $this->tablesOk,
            'tables_failed' => $this->tablesFailed,
            'rows_read' => $this->rowsRead,
            'rows_inserted' => $this->rowsInserted,
            'rows_updated' => $this->rowsUpdated,
            'duration_ms' => $this->durationMs,
            'error_message' => $this->errorMessage,
        ];
    }
}
