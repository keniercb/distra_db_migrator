<?php

declare(strict_types=1);

return [
    'default' => env('DB_CONNECTION', 'pgsql'),

    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],

        // BD de la propia API (log de migraciones, §5).
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'dm_api'),
            'username' => env('DB_USERNAME', 'postgres'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ],

        // Master: origen de los datos maestros (distra_develop).
        'pgsql_master' => [
            'driver' => 'pgsql',
            'host' => env('DM_MASTER_HOST', '127.0.0.1'),
            'port' => env('DM_MASTER_PORT', '5432'),
            'database' => env('DM_MASTER_DATABASE', 'distra_develop'),
            'username' => env('DM_MASTER_USERNAME', 'postgres'),
            'password' => env('DM_MASTER_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => env('DM_MASTER_SCHEMA', 'mod_datosmaestros'),
            'sslmode' => 'prefer',
        ],
        // Las conexiones de los DESTINOS se registran dinámicamente en runtime
        // (ConfigDestinationRegistry + DestinationConfig::connectionConfig()).
    ],
];
