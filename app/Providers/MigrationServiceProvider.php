<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Migration\DependencyResolverInterface;
use App\Contracts\Migration\DestinationRegistryInterface;
use App\Contracts\Migration\DestinationWriterInterface;
use App\Contracts\Migration\MigrationLogRepositoryInterface;
use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\Contracts\Migration\SequenceSynchronizerInterface;
use App\Contracts\Migration\SourceReaderInterface;
use App\Contracts\Migration\TableMigratorInterface;
use Illuminate\Support\ServiceProvider;
use App\Repositories\Migration\CatalogDependencyResolver;
use App\Repositories\Migration\ConfigDestinationRegistry;
use App\Repositories\Migration\EloquentMigrationLogRepository;
use App\Repositories\Migration\PostgresDestinationWriter;
use App\Repositories\Migration\PostgresSequenceSynchronizer;
use App\Repositories\Migration\PostgresSourceReader;
use App\Services\Migration\MigrationOrchestrator;
use App\Services\Migration\UpsertTableMigrator;
use App\Support\Migration\AdvisoryLockGuard;

/**
 * Enlaces contrato → implementación (§4.2). Toda la app depende de los
 * contratos; los detalles PostgreSQL se resuelven aquí (inversión de dependencias).
 */
final class MigrationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/data_migration.php', 'data_migration');

        $this->app->bind(SourceReaderInterface::class, PostgresSourceReader::class);
        $this->app->bind(DestinationWriterInterface::class, PostgresDestinationWriter::class);
        $this->app->bind(SequenceSynchronizerInterface::class, PostgresSequenceSynchronizer::class);
        $this->app->bind(DependencyResolverInterface::class, CatalogDependencyResolver::class);
        $this->app->bind(DestinationRegistryInterface::class, ConfigDestinationRegistry::class);
        $this->app->bind(TableMigratorInterface::class, UpsertTableMigrator::class);
        $this->app->bind(MigrationOrchestratorInterface::class, MigrationOrchestrator::class);
        $this->app->bind(MigrationLogRepositoryInterface::class, EloquentMigrationLogRepository::class);

        $this->app->singleton(AdvisoryLockGuard::class);

        // Parámetros primitivos de la estrategia (defaults de config, §6).
        $this->app->when(UpsertTableMigrator::class)
            ->needs('$chunkSize')
            ->give(fn (): int => (int) config('data_migration.defaults.chunk_size', 500));

        $this->app->when(UpsertTableMigrator::class)
            ->needs('$syncSequences')
            ->give(fn (): bool => (bool) config('data_migration.defaults.sync_sequences', true));

        $this->app->when(UpsertTableMigrator::class)
            ->needs('$disableTriggers')
            ->give(fn (): bool => (bool) config('data_migration.defaults.disable_triggers', true));

        $this->app->when(UpsertTableMigrator::class)
            ->needs('$statementTimeoutMs')
            ->give(fn (): int => (int) config('data_migration.defaults.statement_timeout', 300000));

        $this->app->when(UpsertTableMigrator::class)
            ->needs('$strategy')
            ->give(fn (): string => (string) config('data_migration.defaults.strategy', 'upsert'));

        $this->app->when(MigrationOrchestrator::class)
            ->needs('$concurrencyGuard')
            ->give(fn (): bool => (bool) config('data_migration.defaults.concurrency_guard', true));
    }

    public function boot(): void
    {
        //
    }
}
