<?php

declare(strict_types=1);

use App\DataTransferObjects\Migration\DestinationConfig;
use App\Exceptions\Migration\DestinationNotFoundException;
use App\Repositories\Migration\ConfigDestinationRegistry;

it('ignora destinos disabled y expone los habilitados', function () {
    config([
        'data_migration.destinations' => [
            'sucursal_oeste' => [
                'enabled' => true, 'driver' => 'pgsql', 'host' => '10.0.0.1',
                'port' => 5432, 'database' => 'oeste', 'username' => 'u',
                'password' => 'p', 'schema' => 'mod_datosmaestros',
            ],
            'sucursal_este' => [
                'enabled' => false, 'host' => '10.0.0.2', 'database' => 'este',
                'username' => 'u', 'password' => 'p',
            ],
        ],
    ]);

    $registry = new ConfigDestinationRegistry(app('db'));

    $enabled = $registry->enabled();

    expect(array_keys($enabled))->toBe(['sucursal_oeste'])
        ->and($registry->get('sucursal_oeste'))->toBeInstanceOf(DestinationConfig::class)
        ->and(fn () => $registry->get('sucursal_este'))->toThrow(DestinationNotFoundException::class)
        ->and(fn () => $registry->get('inexistente'))->toThrow(DestinationNotFoundException::class);
});

it('registra conexiones dinámicas en runtime (sin tocar config/database.php)', function () {
    config([
        'data_migration.destinations' => [
            'sucursal_oeste' => [
                'enabled' => true, 'driver' => 'pgsql', 'host' => '10.0.0.1',
                'port' => 5433, 'database' => 'dm_oeste', 'username' => 'usr',
                'password' => 'pwd', 'schema' => 'mod_datosmaestros',
            ],
        ],
    ]);

    $registry = new ConfigDestinationRegistry(app('db'));

    $destination = $registry->get('sucursal_oeste');

    expect($destination->connectionName())->toBe('dm_destination_sucursal_oeste');

    $connection = config('database.connections.dm_destination_sucursal_oeste');

    expect($connection)->toBeArray()
        ->and($connection['database'])->toBe('dm_oeste')
        ->and($connection['host'])->toBe('10.0.0.1')
        ->and($connection['search_path'])->toBe('mod_datosmaestros,public');
});

it('materializa DestinationConfig desde config con defaults', function () {
    config([
        'data_migration.destinations' => [
            'minimo' => ['host' => 'h'],
        ],
    ]);

    $registry = new ConfigDestinationRegistry(app('db'));

    $destination = $registry->get('minimo');

    expect($destination->driver)->toBe('pgsql')
        ->and($destination->port)->toBe(5432)
        ->and($destination->schema)->toBe('public')
        ->and($destination->enabled)->toBeTrue();
});
