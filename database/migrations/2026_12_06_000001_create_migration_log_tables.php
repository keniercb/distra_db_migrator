<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tablas del log de migraciones (3 niveles: run → target → table result).
 * DDL equivalente al diseño (§5.1): BIGSERIAL, JSONB y CHECK nativos en PostgreSQL;
 * portable a SQLite para la suite de tests (driver check).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('migration_runs', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->nullable();
            $table->string('status', 24)->default('pending');
            $table->string('triggered_by', 120)->nullable();
            $table->jsonb('request_payload')->nullable();
            $table->integer('destinations_planned')->default(0);
            $table->integer('tables_planned')->default(0);
            $table->bigInteger('total_rows_read')->default(0);
            $table->bigInteger('total_rows_inserted')->default(0);
            $table->bigInteger('total_rows_updated')->default(0);
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->bigInteger('duration_ms')->nullable();
            $table->timestampsTz();
        });

        Schema::create('migration_targets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('migration_run_id');
            $table->string('destination_key', 64);
            $table->string('connection_name', 64);
            $table->string('schema_name', 64);
            $table->string('status', 24)->default('pending');
            $table->integer('tables_ok')->default(0);
            $table->integer('tables_failed')->default(0);
            $table->bigInteger('rows_inserted')->default(0);
            $table->bigInteger('rows_updated')->default(0);
            $table->text('error_message')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->bigInteger('duration_ms')->nullable();
            $table->unique(['migration_run_id', 'destination_key']);
            $table->foreign('migration_run_id')->references('id')->on('migration_runs')->onDelete('cascade');
        });

        Schema::create('migration_table_results', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('migration_run_id');
            $table->unsignedBigInteger('migration_target_id');
            $table->string('table_name', 64);
            $table->string('strategy', 24)->default('upsert');
            $table->string('status', 24)->default('pending');
            $table->bigInteger('rows_read')->default(0);
            $table->bigInteger('rows_inserted')->default(0);
            $table->bigInteger('rows_updated')->default(0);
            $table->integer('chunks_processed')->default(0);
            $table->bigInteger('duration_ms')->nullable();
            $table->text('error_message')->nullable();
            $table->jsonb('events')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
            $table->unique(['migration_target_id', 'table_name']);
            $table->index(['migration_run_id', 'table_name']);
            $table->foreign('migration_run_id')->references('id')->on('migration_runs')->onDelete('cascade');
            $table->foreign('migration_target_id')->references('id')->on('migration_targets')->onDelete('cascade');
        });

        if (Schema::hasTable('migration_runs')) {
            Schema::table('migration_runs', function (Blueprint $table): void {
                $table->index('started_at');
            });
        }

        // CHECK constraints nativos solo en PostgreSQL (semántica del §5.1 del diseño).
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE migration_runs ADD CONSTRAINT chk_run_status CHECK (status IN (\'pending\',\'running\',\'completed\',\'completed_with_errors\',\'failed\'))');
            DB::statement('ALTER TABLE migration_targets ADD CONSTRAINT chk_target_status CHECK (status IN (\'pending\',\'running\',\'completed\',\'completed_with_errors\',\'failed\'))');
            DB::statement('ALTER TABLE migration_table_results ADD CONSTRAINT chk_result_status CHECK (status IN (\'pending\',\'running\',\'ok\',\'failed\',\'skipped\'))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_table_results');
        Schema::dropIfExists('migration_targets');
        Schema::dropIfExists('migration_runs');
    }
};
