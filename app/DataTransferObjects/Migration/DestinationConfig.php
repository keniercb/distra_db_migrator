<?php

declare(strict_types=1);

namespace App\DataTransferObjects\Migration;

/**
 * Configuración de una base de datos destino (desde config/data_migration.php).
 */
final readonly class DestinationConfig
{
    public function __construct(
        public string $key,
        public bool $enabled,
        public string $driver,
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        public string $password,
        public string $schema,
    ) {
    }

    /**
     * @param  array{enabled?: bool, driver?: string, host?: string, port?: int, database?: string, username?: string, password?: string, schema?: string} $config
     */
    public static function fromArray(string $key, array $config): self
    {
        return new self(
            key: $key,
            enabled: (bool) ($config['enabled'] ?? true),
            driver: (string) ($config['driver'] ?? 'pgsql'),
            host: (string) ($config['host'] ?? '127.0.0.1'),
            port: (int) ($config['port'] ?? 5432),
            database: (string) ($config['database'] ?? ''),
            username: (string) ($config['username'] ?? ''),
            password: (string) ($config['password'] ?? ''),
            schema: (string) ($config['schema'] ?? 'public'),
        );
    }

    /**
     * Nombre de la conexión Laravel registrada dinámicamente en runtime.
     */
    public function connectionName(): string
    {
        return 'dm_destination_'.$this->key;
    }

    /**
     * Array de conexión estilo Laravel (config/database.php) para registro dinámico.
     *
     * @return array{name: string, driver: string, host: string, port: int, database: string, username: string, password: string, schema: string, charset: string, search_path: string, sslmode: string}
     */
    public function connectionConfig(): array
    {
        return [
            'name' => $this->connectionName(),
            'driver' => 'pgsql',
            'host' => $this->host,
            'port' => $this->port,
            'database' => $this->database,
            'username' => $this->username,
            'password' => $this->password,
            'schema' => $this->schema,
            'charset' => 'utf8',
            'search_path' => $this->schema.',public',
            'sslmode' => 'prefer',
        ];
    }
}
