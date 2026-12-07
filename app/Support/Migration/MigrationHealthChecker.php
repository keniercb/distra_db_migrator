<?php

declare(strict_types=1);

namespace App\Support\Migration;

use App\Contracts\Migration\DestinationRegistryInterface;
use Illuminate\Database\DatabaseManager;

/**
 * Chequeo de conectividad y latencia del master y de cada destino (GET /health).
 */
final class MigrationHealthChecker
{
    public function __construct(
        private readonly DestinationRegistryInterface $registry,
        private readonly DatabaseManager $database,
    ) {
    }

    /**
     * @return array<string, mixed> Estructura del §7.3 del diseño.
     */
    public function check(): array
    {
        return [
            'master' => $this->checkMaster(),
            'destinations' => $this->checkDestinations(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function checkMaster(): array
    {
        $connection = (string) config('data_migration.master.connection', 'pgsql_master');

        return $this->probe(fn (): array => $this->database->connection($connection)->select('SELECT 1'))
            + ['connection' => $connection];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function checkDestinations(): array
    {
        $destinations = [];

        foreach ($this->registry->enabled() as $key => $destination) {
            $destinations[$key] = $this->probe(
                fn (): array => $this->database->connection($destination->connectionName())->select('SELECT 1')
            );
        }

        return $destinations;
    }

    /**
     * @param  callable(): array $query
     * @return array{ok: bool, latency_ms: float|null, error: string|null}
     */
    private function probe(callable $query): array
    {
        try {
            $start = hrtime(true);
            $query();
            $latencyMs = (hrtime(true) - $start) / 1e6;

            return ['ok' => true, 'latency_ms' => round($latencyMs, 2), 'error' => null];
        } catch (\Throwable $e) {
            return ['ok' => false, 'latency_ms' => null, 'error' => $e->getMessage()];
        }
    }
}
