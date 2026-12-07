<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\MigrationRun;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Item del histórico GET /datamigrations.
 *
 * @property MigrationRun $resource
 */
final class MigrationRunSummaryResource extends JsonResource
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
        ];
    }
}
