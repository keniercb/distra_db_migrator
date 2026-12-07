<?php

declare(strict_types=1);

use App\Contracts\Migration\DestinationRegistryInterface;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\Repositories\Migration\Fakes\FakeDestinationRegistry;

it('GET /health reporta conectividad y latencia de master y destinos', function () {
    // El master se resuelve sobre la conexión sqlite de la suite (siempre accesible).
    config(['data_migration.master.connection' => 'sqlite']);

    // Destino inalcanzable: se reporta ok=false con el error (§7.3).
    app()->instance(DestinationRegistryInterface::class, new FakeDestinationRegistry([
        'sucursal_oeste' => DestinationConfig::fromArray('sucursal_oeste', [
            'host' => '127.0.0.1', 'port' => 59999, 'database' => 'x',
            'username' => 'u', 'password' => 'p', 'schema' => 'mod_datosmaestros',
        ]),
    ]));

    $this->getJson('/api/v1/datamigrations/health')
        ->assertOk()
        ->assertJsonPath('data.master.ok', true)
        ->assertJsonPath('data.master.connection', 'sqlite')
        ->assertJsonStructure([
            'data' => [
                'master' => ['connection', 'ok', 'latency_ms'],
                'destinations' => ['sucursal_oeste' => ['ok', 'error']],
            ],
        ]);
});

it('GET /health lista los destinos habilitados', function () {
    config(['data_migration.master.connection' => 'sqlite']);

    app()->instance(DestinationRegistryInterface::class, new FakeDestinationRegistry([
        'a' => DestinationConfig::fromArray('a', []),
        'b' => DestinationConfig::fromArray('b', []),
    ]));

    $this->getJson('/api/v1/datamigrations/health')
        ->assertOk()
        ->assertJsonCount(2, 'data.destinations');
});
