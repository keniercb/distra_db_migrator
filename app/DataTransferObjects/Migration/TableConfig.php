<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Configuración de una tabla migrable (desde config/data_migration.php).
 */
final readonly class TableConfig
{
    /**
     * @param  list<string>      $conflictColumns  Columnas del conflict target (PK o las declaradas en config).
     * @param  array<int, string> $dependsOn       Dependencias manuales opcionales (nombres de tablas).
     */
    public function __construct(
        public string $name,
        public array $conflictColumns,
        public array $dependsOn = [],
    ) {
    }

    /**
     * @param  array{conflict_columns?: list<string>, depends_on?: array<int, string>} $options
     */
    public static function fromArray(string $name, array $options = []): self
    {
        return new self(
            name: $name,
            conflictColumns: $options['conflict_columns'] ?? [],
            dependsOn: $options['depends_on'] ?? [],
        );
    }

    /** @return array{name: string, conflict_columns: list<string>, depends_on: array<int, string>} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'conflict_columns' => $this->conflictColumns,
            'depends_on' => $this->dependsOn,
        ];
    }

    public function hasCompositeKey(): bool
    {
        return count($this->conflictColumns) > 1;
    }
}
