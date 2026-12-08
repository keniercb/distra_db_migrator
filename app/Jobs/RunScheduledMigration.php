<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\Exceptions\Migration\ScheduledMigrationIncompleteException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Job diario de migración de datos maestros (00:00, registrado en
 * routes/console.php).
 *
 * §4.7 del diseño: reenvuelve el mismo MigrationOrchestratorInterface que el
 * endpoint POST /run sin refactor, así que hereda todo su comportamiento:
 * orden topológico por FK, upsert con ON CONFLICT, transacción por
 * tabla×destino, advisory lock por destino (RF-11) y log de 3 niveles (RF-06).
 *
 * Los PARÁMETROS de la corrida se especifican DENTRO del job (constantes
 * DEFAULT_*); se pueden sobreescribir al despachar manualmente:
 * RunScheduledMigration::dispatch(destinations: [...], tables: [...]).
 *
 * Registro del resultado:
 * - Persistencia completa (3 niveles): MigrationLogRepositoryInterface, con
 *   triggered_by = 'schedule:daily-00:00' para distinguirlo de corridas API.
 * - Trazas de operación: canal 'data-migration' (storage/logs/data-migration.log).
 */
final class RunScheduledMigration implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    // =========================================================================
    // PARÁMETROS DE LA CORRIDA PROGRAMADA — especifícalos aquí.
    // Claves válidas = entradas de config/data_migration.php (RF-01).
    // =========================================================================

    /**
     * Destinos de la corrida diaria.
     *
     * @var list<string>|null claves de destino; null = todos los habilitados en config.
     */
    public const DEFAULT_DESTINATIONS = ['sucursal_oeste', 'sucursal_este'];

    /**
     * Tablas de la corrida diaria.
     *
     * @var list<string>|null null = todas las tablas habilitadas del config (119).
     */
    public const DEFAULT_TABLES = null;

    /** Marca persistida en migration_runs.triggered_by (trazabilidad RF-06). */
    public const DEFAULT_TRIGGER = 'schedule:daily-00:00';

    /** @var list<string>|null Destinos efectivos de esta instancia. */
    public ?array $destinations;

    /** @var list<string>|null Tablas efectivas de esta instancia. */
    public ?array $tables;

    /** Marca efectiva de esta instancia. */
    public string $trigger;

    /** Un intento por corrida: los fallos quedan en el log de 3 niveles y en failed_jobs. */
    public int $tries = 1;

    /** Tope duro del job en segundos; el statement_timeout por sentencia es de 300 s. */
    public int $timeout = 14400;

    public function __construct(
        ?array $destinations = null,
        ?array $tables = null,
        ?string $trigger = null,
    ) {
        $this->destinations = $destinations ?? self::DEFAULT_DESTINATIONS;
        $this->tables = $tables ?? self::DEFAULT_TABLES;
        $this->trigger = $trigger ?? self::DEFAULT_TRIGGER;

        $this->onQueue(config('data_migration.schedule.queue', 'data-migration'));
    }

    /**
     * Ejecuta la corrida con el mismo contrato que la API.
     */
    public function handle(MigrationOrchestratorInterface $orchestrator): void
    {
        $log = Log::channel('data-migration');

        $log->info('Corrida programada iniciada.', $this->context());

        try {
            $report = $orchestrator->run(new MigrationRequest(
                requestedDestinations: $this->destinations,
                requestedTables: $this->tables,
                triggeredBy: $this->trigger,
            ));
        } catch (Throwable $exception) {
            $log->error('Corrida programada fallida: '.$exception::class, $this->context() + [
                'message' => $exception->getMessage(),
            ]);

            throw $exception;
        }

        $log->info('Corrida programada finalizada.', $this->context() + [
            'run_id' => $report->runId,
            'uuid' => $report->uuid,
            'status' => $report->status,
            'totals' => $report->totals,
            'duration_ms' => $report->durationMs,
            'targets' => collect($report->targets)->map(
                static fn (array $target): array => [
                    'destination_key' => $target['destination_key'],
                    'status' => $target['status'],
                    'tables_ok' => $target['tables_ok'],
                    'tables_failed' => $target['tables_failed'],
                ],
            )->all(),
        ]);

        // RF-05: la corrida continúa tabla a tabla aunque una falle; si hubo
        // fallos (o el estado no es 'completed') se marca el job fallido para
        // que el alertamiento sobre failed_jobs lo detecte.
        $tablesFailed = (int) ($report->totals['tables_failed'] ?? 0);

        if ($tablesFailed > 0 || $report->status !== 'completed') {
            throw new ScheduledMigrationIncompleteException($tablesFailed, $report->runId);
        }
    }

    /**
     * Contexto común de las trazas de operación.
     *
     * @return array<string, mixed>
     */
    private function context(): array
    {
        return [
            'trigger' => $this->trigger,
            'destinations' => $this->destinations ?? '(todas las habilitadas en config)',
            'tables' => $this->tables ?? '(todas las habilitadas en config)',
        ];
    }
}
