<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Corrida de migración (nivel 1 del log).
 */
class MigrationRun extends Model
{
    protected $table = 'migration_runs';

    protected $guarded = [];

    protected $casts = [
        'request_payload' => 'array',
        'destinations_planned' => 'integer',
        'tables_planned' => 'integer',
        'total_rows_read' => 'integer',
        'total_rows_inserted' => 'integer',
        'total_rows_updated' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $run): void {
            $run->uuid ??= (string) Str::uuid();
        });
    }

    /** @return HasMany<MigrationTarget> */
    public function targets(): HasMany
    {
        return $this->hasMany(MigrationTarget::class);
    }
}
