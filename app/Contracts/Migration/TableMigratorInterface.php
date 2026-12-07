<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\DataTransferObjects\Migration\TableResult;

/**
 * Contrato de estrategia de migración por tabla.
 */
interface TableMigratorInterface
{
    /**
     * Migra una tabla hacia un destino. Estrategia: upsert.
     */
    public function migrate(TableConfig $table, DestinationConfig $destination): TableResult;
}
