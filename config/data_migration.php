<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Configuración declarativa de la migración de datos maestros (RF-01)
|--------------------------------------------------------------------------
| Bases de datos destino y tablas se definen AQUÍ, no en código:
| añadir/quitar un destino o una tabla = una entrada de config (escalabilidad
| sin despliegues). Las conflict_columns resuelven el conflict target del
| upsert: por defecto la PK del origen (sembradas desde pg_constraint del
| master; incluye las 8 compuestas, §2.4). Con omit_columns se declara la
| variante llave natural: el conflicto va por una llave UNIQUE no-PK y las
| columnas listadas (el id del master) no viajan al INSERT (las genera la
| secuencia destino). Ver README §3.
| Credenciales por variables de entorno (12-factor), nunca en el repo.
*/

return [

    'master' => [
        'connection' => env('DM_MASTER_CONNECTION', 'pgsql_master'),
        'schema'     => env('DM_MASTER_SCHEMA', 'mod_datosmaestros'),
    ],

    'defaults' => [
        'strategy'          => 'upsert',   // INSERT ... ON CONFLICT DO UPDATE
        'chunk_size'        => 500,        // filas por lote
        'sync_sequences'    => true,       // setval tras el upsert (RF-07)
        'disable_triggers'  => true,       // dentro de la transacción de tabla (RF-08)
        'statement_timeout' => 300000,     // ms por sentencia
        'concurrency_guard' => true,       // advisory lock por destino (RF-11)
    ],

    // ESCALABILIDAD: añadir una BD destino = una entrada aquí (sin código).
    'destinations' => [
        'sucursal_oeste' => [
            'enabled'  => true,
            'driver'   => 'pgsql',
            'host'     => env('DM_DEST_OESTE_HOST', '127.0.0.1'),
            'port'     => env('DM_DEST_OESTE_PORT', 5432),
            'database' => env('DM_DEST_OESTE_DB', 'dm_destination'),
            'username' => env('DM_DEST_OESTE_USER', 'postgres'),
            'password' => env('DM_DEST_OESTE_PASS', 'postgres'),
            'schema'   => 'mod_datosmaestros',
        ],
        'sucursal_este' => [
            'enabled'  => true,
            'driver'   => 'pgsql',
            'host'     => env('DM_DEST_ESTE_HOST', '127.0.0.1'),
            'port'     => env('DM_DEST_ESTE_PORT', 5432),
            'database' => env('DM_DEST_ESTE_DB', 'dm_destination'),
            'username' => env('DM_DEST_ESTE_USER', 'postgres'),
            'password' => env('DM_DEST_ESTE_PASS', 'postgres'),
            'schema'   => 'mod_datosmaestros',
        ],
        // 'sucursal_norte' => [ ... ],   // próximos destinos: solo una entrada.
    ],

    // ESCALABILIDAD: añadir/excluir una tabla = una entrada aquí.
    // 'conflict_columns' es la PK del master (auto-resuelta); 'depends_on'
    // opcional fuerza orden manual cuando el negocio lo requiera.
    // Sembrado desde pg_constraint del master (artesano: data-migration:seed-tables).
    //
    // VARIANTE LLAVE NATURAL (omit_columns): si en el destino ya existen filas
    // con ids ocupados que colisionarían con los del master, el conflicto puede
    // ir por una llave UNIQUE no-PK y el id del master no viaja (lo genera la
    // secuencia destino):
    //   'nom_pais' => [
    //       'conflict_columns' => ['codigopais'],
    //       'omit_columns'     => ['idpais'],
    //   ],
    // Precondiciones: UNIQUE exacto sobre las conflict_columns (NOT NULL) en
    // destino, y que ninguna otra tabla migrable referencie a esta por el id
    // omitido (tabla hoja: si tiene hijas, sus FK seguirían apuntando al id
    // del master). Un re-seed con data-migration:seed-tables NO preserva esta
    // entrada: reaplicarla a mano tras revisar el diff.
    'tables' => [
        //'dat_marcanaturaleza' => ['conflict_columns' => ['idmarca', 'idnaturaleza']],  // PK compuesta
        //'dat_monedaentidad' => ['conflict_columns' => ['idmonedaentidad']],
        //'nom_marca' => ['conflict_columns' => ['idmarca']],
        //'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        //'nom_naturaleza' => ['conflict_columns' => ['idnaturaleza']],
        'nom_pais' => ['conflict_columns' => ['idpais']],
        //'nom_subsistema' => ['conflict_columns' => ['idsubsistema']],
    ],

    // Tablas SIN PK: no admiten ON CONFLICT; excluidas por defecto (RF-12).
    'excluded' => ['his_tasa', 'tmp_impproductoerror', 'tmp_indicadorexcel', 'v_idindicador'],

    // Job programado diario (README §8, registrado en routes/console.php).
    // Los PARÁMETROS de la corrida (destinos/tablas) viven en el propio job:
    // App\Jobs\RunScheduledMigration (constantes DEFAULT_*).
    'schedule' => [
        'enabled'  => env('DM_SCHEDULE_ENABLED', true),
        'time'     => env('DM_SCHEDULE_TIME', '00:00'),
        'timezone' => env('DM_SCHEDULE_TIMEZONE', 'America/Caracas'),
        'queue'    => env('DM_SCHEDULE_QUEUE', 'data-migration'),
    ],
];
