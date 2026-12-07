<?php

declare(strict_types=1);

namespace App\Repositories\Migration;

use App\Contracts\Migration\DestinationRegistryInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\Exceptions\Migration\DestinationNotFoundException;
use Illuminate\Database\DatabaseManager;

/**
 * Registro de destinos desde config (RF-01: añadir destino = entrada de config).
 * Registra cada destino como conexión Laravel en runtime (patrón Factory, §4.5),
 * sin editar config/database.php.
 */
final class ConfigDestinationRegistry implements DestinationRegistryInterface
{
    public function __construct(
        private readonly DatabaseManager $database,
    ) {
    }

    public function enabled(): array
    {
        $destinations = [];

        foreach (config('data_migration.destinations', []) as $key => $config) {
            $destination = DestinationConfig::fromArray((string) $key, is_array($config) ? $config : []);

            if (! $destination->enabled) {
                continue;
            }

            $this->ensureConnectionRegistered($destination);
            $destinations[$destination->key] = $destination;
        }

        return $destinations;
    }

    public function get(string $key): DestinationConfig
    {
        $config = config("data_migration.destinations.{$key}");

        if (! is_array($config)) {
            throw DestinationNotFoundException::notConfigured($key);
        }

        $destination = DestinationConfig::fromArray($key, $config);

        if (! $destination->enabled) {
            throw DestinationNotFoundException::disabled($key);
        }

        $this->ensureConnectionRegistered($destination);

        return $destination;
    }

    /**
     * Materializa la conexión dinámica en el DatabaseManager (runtime).
     */
    private function ensureConnectionRegistered(DestinationConfig $destination): void
    {
        $name = $destination->connectionName();

        if (config("database.connections.{$name}") === null) {
            config(["database.connections.{$name}" => $destination->connectionConfig()]);
            $this->database->purge($name);
        }
    }
}
