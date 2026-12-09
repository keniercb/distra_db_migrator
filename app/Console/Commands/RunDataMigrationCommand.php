<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Contracts\Migration\MigrationOrchestratorInterface;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\Exceptions\Migration\MigrationException;
use Illuminate\Console\Command;

/**
 * Comando artisan de la corrida de migración de datos maestros.
 *
 * Ejecuta la MISMA corrida que POST /api/v1/datamigrations/run: reenvuelve el
 * MigrationOrchestratorInterface sin refactor (SOLID-D, §4.7 del diseño), así
 * que hereda todo su comportamiento: orden topológico por FK, upsert con ON
 * CONFLICT, transacción por tabla×destino, advisory lock por destino (RF-11)
 * y log de 3 niveles (RF-06).
 *
 * Las TABLAS y destinos se LEEN DESDE config/data_migration.php (RF-01):
 * sin opciones, migra todo lo habilitado en la configuración. Las opciones
 * --destinations/--tables solo estrechan el alcance (RF-09), igual que el
 * payload opcional de la API.
 *
 * Ejemplos:
 *
 *   php artisan data-migration:run                            # todo lo habilitado en config
 *   php artisan data-migration:run --destinations=sucursal_oeste
 *   php artisan data-migration:run --tables=nom_pais,nom_moneda
 *   php artisan data-migration:run -v                          # detalle por tabla
 *
 * Exit code: 0 = completed; 1 = completed_with_errors / failed / error de
 * config o concurrencia (para cron y alertamiento).
 */
final class RunDataMigrationCommand extends Command
{
    /** Marca persistida en migration_runs.triggered_by (trazabilidad RF-06). */
    public const TRIGGER = 'artisan:data-migration:run';

    protected $signature = 'data-migration:run
        {--destinations= : Claves de destino separadas por coma (default: todas las habilitadas en config)}
        {--tables= : Tablas separadas por coma (default: todas las habilitadas en config)}';

    protected $description = 'Ejecuta la migración de las tablas leídas desde config/data_migration.php (misma corrida que POST /run)';

    public function handle(MigrationOrchestratorInterface $orchestrator): int
    {
        $request = new MigrationRequest(
            requestedDestinations: $this->commaOption('destinations'),
            requestedTables: $this->commaOption('tables'),
            triggeredBy: self::TRIGGER,
        );

        try {
            $report = $orchestrator->run($request);
        } catch (MigrationException $exception) {
            // Destino/tabla no configurados, corrida activa (RF-11) o ciclo de
            // dependencias: mensaje limpio, sin stack trace, en CLI.
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->renderReport($report);

        return $report->status === 'completed' ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Imprime el informe: encabezado con estado, tabla por destino, totales y
     * detalle de fallos (siempre visible, RF-05); -v añade el detalle por tabla.
     */
    private function renderReport(MigrationReport $report): void
    {
        $uuid = $report->uuid !== null ? " ({$report->uuid})" : '';
        $headline = "Corrida #{$report->runId}{$uuid} — estado: {$report->status}";

        match ($report->status) {
            'completed' => $this->info($headline),
            'completed_with_errors' => $this->warn($headline),
            default => $this->error($headline),
        };

        $this->table(
            ['Destino', 'Estado', 'Tablas OK', 'Fallidas', 'Insertadas', 'Actualizadas', 'Duración (ms)'],
            array_map($this->targetRow(...), $report->targets),
        );

        $totals = $report->totals;

        $this->line(sprintf(
            'Totales: %d destino(s) · %d tabla(s) planeada(s) · %d OK · %d fallida(s) · %d fila(s) leída(s) · %d insertada(s) · %d actualizada(s) · %d ms',
            (int) ($totals['destinations'] ?? 0),
            (int) ($totals['tables_planned'] ?? 0),
            (int) ($totals['tables_ok'] ?? 0),
            (int) ($totals['tables_failed'] ?? 0),
            (int) ($totals['rows_read'] ?? 0),
            (int) ($totals['rows_inserted'] ?? 0),
            (int) ($totals['rows_updated'] ?? 0),
            (int) ($report->durationMs ?? 0),
        ));

        $this->renderFailures($report);

        if ($this->getOutput()->isVerbose()) {
            $this->renderTableResults($report);
        }
    }

    /**
     * Fila de la tabla por destino a partir del array de resultados del informe.
     *
     * @param  array<string, mixed> $target
     * @return list<mixed>
     */
    private function targetRow(array $target): array
    {
        return [
            (string) ($target['destination_key'] ?? '—'),
            (string) ($target['status'] ?? '—'),
            (int) ($target['tables_ok'] ?? 0),
            (int) ($target['tables_failed'] ?? 0),
            (int) ($target['rows_inserted'] ?? 0),
            (int) ($target['rows_updated'] ?? 0),
            isset($target['duration_ms']) ? (int) $target['duration_ms'] : '—',
        ];
    }

    /**
     * Detalle de fallos de tabla y de destino: siempre visible (RF-05).
     */
    private function renderFailures(MigrationReport $report): void
    {
        $failures = [];

        foreach ($report->targets as $target) {
            $destination = (string) ($target['destination_key'] ?? '?');

            foreach ($target['table_results'] ?? [] as $result) {
                if (($result['status'] ?? null) !== 'failed') {
                    continue;
                }

                $failures[] = sprintf(
                    '%s::%s — %s',
                    $destination,
                    (string) ($result['table'] ?? '?'),
                    (string) ($result['error_message'] ?? '(sin detalle)'),
                );
            }

            if (($target['error_message'] ?? null) !== null) {
                $failures[] = sprintf('%s — %s', $destination, (string) $target['error_message']);
            }
        }

        if ($failures === []) {
            return;
        }

        $this->warn('Detalle de fallos (la corrida continuó tabla a tabla, RF-05):');

        foreach ($failures as $failure) {
            $this->warn('  - '.$failure);
        }
    }

    /**
     * Detalle por tabla de cada destino (solo con -v).
     */
    private function renderTableResults(MigrationReport $report): void
    {
        foreach ($report->targets as $target) {
            foreach ($target['table_results'] ?? [] as $result) {
                $this->line(sprintf(
                    '%s::%s — %s · %d fila(s) leída(s) · %d insertada(s) · %d actualizada(s) · %d chunk(s) · %d ms',
                    (string) ($target['destination_key'] ?? '?'),
                    (string) ($result['table'] ?? '?'),
                    (string) ($result['status'] ?? '?'),
                    (int) ($result['rows_read'] ?? 0),
                    (int) ($result['rows_inserted'] ?? 0),
                    (int) ($result['rows_updated'] ?? 0),
                    (int) ($result['chunks_processed'] ?? 0),
                    (int) ($result['duration_ms'] ?? 0),
                ));
            }
        }
    }

    /**
     * Convierte una opción CLI "a,b, c" en list<string>.
     *
     * @param  string $option nombre de la opción sin prefijo --
     * @return list<string>|null null = no filtrar (todo lo habilitado en config)
     */
    private function commaOption(string $option): ?array
    {
        $raw = $this->option($option);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $items = array_map('trim', explode(',', $raw));

        return array_values(array_filter($items, static fn (string $item): bool => $item !== ''));
    }
}
