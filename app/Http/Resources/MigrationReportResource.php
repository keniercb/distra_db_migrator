<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\DataTransferObjects\Migration\MigrationReport;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Informe síncrono de POST /run (§7.2 del diseño).
 *
 * @property MigrationReport $resource
 */
final class MigrationReportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->toArray();
    }
}
