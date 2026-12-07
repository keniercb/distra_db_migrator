<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MigrationRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Detalle de una corrida: destinos y resultados por tabla (3 niveles, RF-06).
 *
 * @property MigrationRun $resource
 */
final class MigrationRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'uuid' => $this->resource->uuid,
            'status' => $this->resource->status,
            'triggered_by' => $this->resource->triggered_by,
            'request_payload' => $this->resource->request_payload,
            'destinations_planned' => $this->resource->destinations_planned,
            'tables_planned' => $this->resource->tables_planned,
            'totals' => [
                'rows_read' => $this->resource->total_rows_read,
                'rows_inserted' => $this->resource->total_rows_inserted,
                'rows_updated' => $this->resource->total_rows_updated,
            ],
            'started_at' => $this->resource->started_at?->toISOString(),
            'finished_at' => $this->resource->finished_at?->toISOString(),
            'duration_ms' => $this->resource->duration_ms,
            'targets' => MigrationTargetResource::collection($this->resource->relationLoaded('targets') ? $this->resource->targets : $this->resource->targets()->get()),
        ];
    }
}
