<?php

declare(strict_types=1);

namespace App\Exceptions\Migration;

/**
 * El conflict target declarado no es utilizable como destino de un
 * ON CONFLICT en el destino: falta el índice UNIQUE exacto sobre las
 * conflict_columns (error 42P10 de PostgreSQL) o alguna es nullable.
 * La tabla se marca failed con este mensaje, sin abortar la corrida (RF-05).
 */
class InvalidConflictTargetException extends MigrationException
{
    /**
     * @param  list<string>  $conflictColumns
     */
    public static function noUniqueIndex(string $table, string $destinationKey, array $conflictColumns): self
    {
        return new self(sprintf(
            "La tabla '%s' en el destino '%s' no tiene un indice UNIQUE sobre (%s): "
            .'ON CONFLICT (%s) requiere un indice unico exacto sobre esas columnas (failed-fast, sin cargar datos).',
            $table,
            $destinationKey,
            implode(', ', $conflictColumns),
            implode(', ', $conflictColumns),
        ));
    }

    /**
     * @param  list<string>  $columns
     */
    public static function nullableColumns(string $table, string $destinationKey, array $columns): self
    {
        return new self(sprintf(
            "Las conflict_columns (%s) de la tabla '%s' (destino '%s') deben ser NOT NULL: "
            .'con NULL la paginacion keyset salta filas y ON CONFLICT nunca conflictual (duplicaria en cada corrida).',
            implode(', ', $columns),
            $table,
            $destinationKey,
        ));
    }

    /**
     * @param  list<string>  $columns
     */
    public static function missingColumns(string $table, string $destinationKey, array $columns): self
    {
        return new self(sprintf(
            "Las conflict_columns (%s) no existen en la tabla '%s' del destino '%s'.",
            implode(', ', $columns),
            $table,
            $destinationKey,
        ));
    }
}
