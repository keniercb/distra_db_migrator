<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Configuración de una tabla migrable (desde config/data_migration.php).
 */
final readonly class TableConfig
{
    /**
     * @param  list<string>      $conflictColumns  Columnas del conflict target (la PK, o una llave UNIQUE declarada en config).
     * @param  array<int, string> $dependsOn       Dependencias manuales opcionales (nombres de tablas).
     * @param  list<string>      $omitColumns      Columnas que NO viajan del master al INSERT (p. ej. el id entero
     *                                             cuando el destino ya tiene ids ocupados y se conflicta por una
     *                                             llave natural): las genera el DEFAULT/secuencia del destino.
     *                                             Deben ser disjuntas de $conflictColumns (lo valida el migrador).
     */
    public function __construct(
        public string $name,
        public array $conflictColumns,
        public array $dependsOn = [],
        public array $omitColumns = [],
    ) {
    }

    /**
     * @param  array{conflict_columns?: list<string>, depends_on?: array<int, string>, omit_columns?: list<string>} $options
     */
    public static function fromArray(string $name, array $options = []): self
    {
        return new self(
            name: $name,
            conflictColumns: $options['conflict_columns'] ?? [],
            dependsOn: $options['depends_on'] ?? [],
            omitColumns: $options['omit_columns'] ?? [],
        );
    }

    /** @return array{name: string, conflict_columns: list<string>, depends_on: array<int, string>, omit_columns: list<string>} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'conflict_columns' => $this->conflictColumns,
            'depends_on' => $this->dependsOn,
            'omit_columns' => $this->omitColumns,
        ];
    }

    public function hasCompositeKey(): bool
    {
        return count($this->conflictColumns) > 1;
    }

    public function hasOmittedColumns(): bool
    {
        return $this->omitColumns !== [];
    }

    /**
     * Columnas candidatas a realinear su secuencia en destino (RF-07).
     *
     * En modo omit_columns son las omitidas (la PK real, generada por la
     * secuencia del destino); en modo clásico, la PK simple del conflict
     * target. Lista vacía = no hay una única secuencia que realinear.
     *
     * @return list<string>
     */
    public function sequenceColumns(): array
    {
        if ($this->omitColumns !== []) {
            return array_values($this->omitColumns);
        }

        return count($this->conflictColumns) === 1 ? array_values($this->conflictColumns) : [];
    }
}
