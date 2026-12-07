<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Resultado por base de datos destino dentro de una corrida (nivel 2 del log).
 */
class MigrationTarget extends Model
{
    protected $table = 'migration_targets';

    protected $guarded = [];

    protected $casts = [
        'tables_ok' => 'integer',
        'tables_failed' => 'integer',
        'rows_inserted' => 'integer',
        'rows_updated' => 'integer',
        'duration_ms' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    /** @return BelongsTo<MigrationRun, self> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'migration_run_id');
    }

    /** @return HasMany<MigrationTableResult> */
    public function results(): HasMany
    {
        return $this->hasMany(MigrationTableResult::class, 'migration_target_id');
    }
}
