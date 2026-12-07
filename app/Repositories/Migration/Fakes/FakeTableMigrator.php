<?php

declare(strict_types=1);

namespace App\Repositories\Migration\Fakes;

use App\Contracts\Migration\TableMigratorInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\DataTransferObjects\Migration\TableResult;
use RuntimeException;

/**
 * Spy del migrador de tablas: registra las llamadas y permite fallar selectivamente
 * por (destino, tabla) — tests #13 y #9 del catálogo.
 */
final class FakeTableMigrator implements TableMigratorInterface
{
    /** @var list<array{destination: string, table: string}> */
    public array $calls = [];

    /** @var array<string, string> "destino|tabla" => mensaje de error */
    public array $failures = [];

    /**
     * Hace fallar la migración de una tabla en un destino concreto.
     */
    public function failOn(string $destinationKey, string $table, string $message = 'fallo inyectado'): self
    {
        $this->failures[$destinationKey.'|'.$table] = $message;

        return $this;
    }

    public function migrate(TableConfig $table, DestinationConfig $destination): TableResult
    {
        $this->calls[] = ['destination' => $destination->key, 'table' => $table->name];

        if (isset($this->failures[$destination->key.'|'.$table->name])) {
            throw new RuntimeException($this->failures[$destination->key.'|'.$table->name]);
        }

        return TableResult::ok(
            table: $table->name,
            rowsRead: 1,
            rowsInserted: 1,
            rowsUpdated: 0,
            chunksProcessed: 1,
            durationMs: 1,
        );
    }
}
