<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Resultado por tabla dentro de un destino (nivel 3 del log).
 */
class MigrationTableResult extends Model
{
    protected $table = 'migration_table_results';

    protected $guarded = [];

    protected $casts = [
        'rows_read' => 'integer',
        'rows_inserted' => 'integer',
        'rows_updated' => 'integer',
        'chunks_processed' => 'integer',
        'duration_ms' => 'integer',
        'events' => 'array',
    ];

    /** @return BelongsTo<MigrationRun, self> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(MigrationRun::class, 'migration_run_id');
    }

    /** @return BelongsTo<MigrationTarget, self> */
    public function target(): BelongsTo
    {
        return $this->belongsTo(MigrationTarget::class, 'migration_target_id');
    }
}
