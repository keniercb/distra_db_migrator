<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;

/**
 * Contrato de realineación de secuencias del destino.
 */
interface SequenceSynchronizerInterface
{
    /**
     * Realinea la secuencia de la PK del destino con el máximo valor insertado.
     */
    public function synchronize(TableConfig $table, DestinationConfig $destination): void;
}
