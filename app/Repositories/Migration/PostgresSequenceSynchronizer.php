<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\SequenceSynchronizerInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Realinea la secuencia de la PK del destino al máximo insertado (RF-07):
 *
 *   SELECT setval('schema.sec_x', (SELECT MAX(pk) FROM schema.tbl) + 1, false)
 *
 * Las PKs del esquema usan defaults `nextval('sec_*'::regclass)` (112 secuencias
 * sec_*, §2.4); el nombre de la secuencia se resuelve desde information_schema.
 * Tablas con PK compuesta o sin secuencia asociada: sin operación (el aviso se
 * registra en los events del resultado de la tabla).
 *
 * La columna a realinear se resuelve desde TableConfig::sequenceColumns():
 * en modo omit_columns es la columna omitida (la PK destino, generada por su
 * secuencia: el conflict target es una llave natural sin secuencia); en modo
 * clásico, la PK simple del conflict target.
 */
final class PostgresSequenceSynchronizer implements SequenceSynchronizerInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {
    }

    public function synchronize(TableConfig $table, DestinationConfig $destination): void
    {
        foreach ($table->sequenceColumns() as $pkColumn) {
            $this->synchronizeColumn($table, $destination, $pkColumn);
        }
    }

    private function synchronizeColumn(TableConfig $table, DestinationConfig $destination, string $pkColumn): void
    {
        $connection = $this->connection($destination);

        $column = $connection->selectOne(
            <<<'SQL'
            SELECT column_default
            FROM information_schema.columns
            WHERE table_schema = :schema
              AND table_name = :table
              AND column_name = :column
            SQL,
            [
                'schema' => $destination->schema,
                'table' => $table->name,
                'column' => $pkColumn,
            ],
        );

        if ($column === null || $column->column_default === null) {
            return; // columna sin default de secuencia: nada que realinear
        }

        $sequence = $this->extractSequenceName((string) $column->column_default);

        if ($sequence === null) {
            return;
        }

        $max = $connection->selectOne(
            sprintf('SELECT MAX("%s") AS max_id FROM "%s"."%s"', $pkColumn, $destination->schema, $table->name),
        );

        if ($max === null || $max->max_id === null) {
            return; // destino vacío: la secuencia conserva su valor inicial
        }

        $nextValue = (int) $max->max_id + 1;

        $connection->selectOne(
            'SELECT setval(?::regclass, ?::bigint, false)',
            [$sequence, $nextValue],
        );
    }

    /**
     * Extrae el nombre calificado de la secuencia del default `nextval('...'::regclass)`.
     * Soporta las dos formas presentes en el dump (§2):
     *   nextval('"mod_datosmaestros".sec_idpais_seq'::regclass)
     *   nextval(('mod_datosmaestros.sec_datmoneda_seq'::text)::regclass)
     */
    private function extractSequenceName(string $default): ?string
    {
        if (preg_match("/nextval\s*\(\s*\(?\s*'([^']+)'::/i", $default, $matches) !== 1) {
            return null;
        }

        $sequence = str_replace('"', '', $matches[1]);

        return $sequence !== '' ? $sequence : null;
    }

    private function connection(DestinationConfig $destination): ConnectionInterface
    {
        return $this->database->connection($destination->connectionName());
    }
}
