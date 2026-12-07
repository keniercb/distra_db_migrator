<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MigrationTableResult;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resultado de una tabla dentro de un destino (nivel 3, RF-04).
 *
 * @property MigrationTableResult $resource
 */
final class MigrationTableResultResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'table' => $this->resource->table_name,
            'status' => $this->resource->status,
            'strategy' => $this->resource->strategy,
            'rows_read' => $this->resource->rows_read,
            'rows_inserted' => $this->resource->rows_inserted,
            'rows_updated' => $this->resource->rows_updated,
            'chunks_processed' => $this->resource->chunks_processed,
            'duration_ms' => $this->resource->duration_ms,
            'error_message' => $this->resource->error_message,
            'events' => $this->resource->events ?? [],
        ];
    }
}
