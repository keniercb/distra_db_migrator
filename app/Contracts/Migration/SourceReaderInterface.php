<?php

declare(strict_types=1);

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\TableConfig;
use Generator;

/**
 * Contrato de lectura del origen (master).
 */
interface SourceReaderInterface
{
    /**
     * Lee la tabla del master por chunks ordenados por la PK (keyset pagination).
     *
     * @param  TableConfig $table      Tabla a leer (con sus conflict columns = PK).
     * @param  int         $chunkSize  Tamaño del lote (filas).
     * @return Generator<int, list<array<string, mixed>>> Generador de chunks; cada chunk es una lista de filas (arrays asociativos columna => valor).
     */
    public function readChunks(TableConfig $table, int $chunkSize): Generator;
}
