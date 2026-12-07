<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MigrationTarget;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detalle de un destino dentro de la corrida (nivel 2).
 *
 * @property MigrationTarget $resource
 */
final class MigrationTargetResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'destination_key' => $this->resource->destination_key,
            'connection_name' => $this->resource->connection_name,
            'schema_name' => $this->resource->schema_name,
            'status' => $this->resource->status,
            'tables_ok' => $this->resource->tables_ok,
            'tables_failed' => $this->resource->tables_failed,
            'rows_inserted' => $this->resource->rows_inserted,
            'rows_updated' => $this->resource->rows_updated,
            'error_message' => $this->resource->error_message,
            'duration_ms' => $this->resource->duration_ms,
            'table_results' => MigrationTableResultResource::collection(
                $this->resource->relationLoaded('results') ? $this->resource->results : $this->resource->results()->get()
            ),
        ];
    }
}
