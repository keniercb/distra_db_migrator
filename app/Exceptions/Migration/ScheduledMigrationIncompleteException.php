<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * La corrida del job programado terminó con tablas fallidas (RF-05 permite
 * continuar tabla a tabla y el informe queda completo en el log de 3 niveles;
 * el job se marca fallido para que el alertamiento lo detecte).
 */
final class ScheduledMigrationIncompleteException extends MigrationException
{
    public function __construct(int $tablesFailed, int $runId)
    {
        parent::__construct(sprintf(
            'La corrida #%d finalizó con %d tabla(s) fallida(s). '
            .'Detalle: GET /api/v1/datamigrations/%d y canal de log "data-migration".',
            $runId,
            $tablesFailed,
            $runId,
        ));
    }
}
