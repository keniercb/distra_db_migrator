<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;

/**
 * Contrato de escritura hacia un destino.
 */
interface DestinationWriterInterface
{
    /**
     * Ejecuta el upsert de un chunk. Devuelve estadísticas del lote.
     *
     * @param  list<array<string, mixed>> $rows
     */
    public function upsertChunk(TableConfig $table, DestinationConfig $destination, array $rows): ChunkStats;

    /**
     * Verifica que la tabla destino existe y es compatible con la del origen.
     *
     * @throws \App\Exceptions\Migration\DestinationTableMissingException si la tabla no existe en el destino.
     */
    public function assertTableExists(TableConfig $table, DestinationConfig $destination): void;

    /**
     * Deshabilita los triggers de la tabla destino (incluye RI) dentro de la transacción.
     */
    public function disableTriggers(TableConfig $table, DestinationConfig $destination): void;

    /**
     * Restaura los triggers de la tabla destino.
     */
    public function enableTriggers(TableConfig $table, DestinationConfig $destination): void;
}
