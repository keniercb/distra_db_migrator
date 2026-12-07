<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Estadísticas de un chunk procesado por el writer.
 */
final readonly class ChunkStats
{
    public function __construct(
        public int $rowsInserted,
        public int $rowsUpdated,
    ) {
    }

    /**
     * Filas leídas/afectadas en el chunk (upsert: toda fila es insert o update).
     */
    public function rowsRead(): int
    {
        return $this->rowsInserted + $this->rowsUpdated;
    }

    public function add(self $other): self
    {
        return new self(
            rowsInserted: $this->rowsInserted + $other->rowsInserted,
            rowsUpdated: $this->rowsUpdated + $other->rowsUpdated,
        );
    }
}
