<?php

declare(strict_types=1);

namespace App\Support\Migration;

use App\DataTransferObjects\Migration\TableConfig;
use App\Exceptions\Migration\TableNotFoundException;

/**
 * Carga las tablas migrables desde config (RF-01: añadir/excluir tabla = entrada de config).
 */
final class TableConfigLoader
{
    /**
     * Tablas configuradas (orden del archivo de config), sin las excluidas.
     *
     * @return array<string, TableConfig> nombre => TableConfig
     */
    public function all(): array
    {
        $excluded = array_flip(config('data_migration.excluded', []));
        $tables = [];

        foreach (config('data_migration.tables', []) as $name => $options) {
            $name = (string) $name;

            if (isset($excluded[$name])) {
                continue;
            }

            $tables[$name] = TableConfig::fromArray($name, is_array($options) ? $options : []);
        }

        return $tables;
    }

    /**
     * Carga todas las tablas o el subconjunto solicitado (RF-09).
     *
     * @param  list<string>|null $requested
     * @return array<string, TableConfig>
     *
     * @throws TableNotFoundException si una tabla solicitada no está configurada o está excluida.
     */
    public function load(?array $requested): array
    {
        $tables = $this->all();

        if ($requested === null || $requested === []) {
            return $tables;
        }

        $subset = [];

        foreach ($requested as $name) {
            $name = (string) $name;

            if (isset($tables[$name])) {
                $subset[$name] = $tables[$name];
                continue;
            }

            if (in_array($name, config('data_migration.excluded', []), true)) {
                throw TableNotFoundException::excluded($name);
            }

            throw TableNotFoundException::notConfigured($name);
        }

        return $subset;
    }
}
