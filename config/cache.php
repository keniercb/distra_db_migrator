<?php

declare(strict_types=1);

return [
    'default' => env('CACHE_STORE', 'file'),
    'stores' => [
        'file' => ['driver' => 'file'],
        'database' => [
            'driver' => 'database',
            'connection' => env('DB_CACHE_CONNECTION', 'pgsql'),
            'table' => 'cache',
        ],
    ],
    'prefix' => env('CACHE_PREFIX', 'dm_cache_'),
];
