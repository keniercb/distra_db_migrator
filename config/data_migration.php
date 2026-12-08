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
| master; incluye las 8 compuestas, §2.4).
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
    'tables' => [
        'conf_asientoscontables' => ['conflict_columns' => ['idconfasiento']],
        'conf_atributoindicador' => ['conflict_columns' => ['idatributoindicador']],
        'conf_documentoprim' => ['conflict_columns' => ['idconfdoc']],
        'conf_entidad' => ['conflict_columns' => ['idconfiguracion']],
        'conf_estructurasubsist' => ['conflict_columns' => ['idconfsubsistema']],
        'conf_indicador' => ['conflict_columns' => ['idusuario']],
        'conf_maestropordserv' => ['conflict_columns' => ['idconfmaestroprodserv']],
        'conf_modeloscontabilizacion' => ['conflict_columns' => ['idconfmodelo']],
        'conf_operacionesentidad' => ['conflict_columns' => ['idconfoperaciones']],
        'conf_plantilla' => ['conflict_columns' => ['idplantilla']],
        'dat_asientocontable' => ['conflict_columns' => ['idasiento']],
        'dat_atributoestatico' => ['conflict_columns' => ['idatributo']],
        'dat_cierre' => ['conflict_columns' => ['idcierre']],
        'dat_cierreejercicio' => ['conflict_columns' => ['idcierreejercicio']],
        'dat_cierreperiodo' => ['conflict_columns' => ['idcierreperiodo']],
        'dat_clientecodigo' => ['conflict_columns' => ['idclientecodigo']],
        'dat_clienteproveedor_habilitar' => ['conflict_columns' => ['idclienteproveedorhabilitar']],
        'dat_clienteproveedorcobropago' => ['conflict_columns' => ['idclienteproveedorcobropago']],
        'dat_clienteproveedorentidad' => ['conflict_columns' => ['idclienteproveedorentidad']],
        'dat_clienteproveedorespaciotrabajo' => ['conflict_columns' => ['idclienteproveedorespacio']],
        'dat_clienteproveedorlinea' => ['conflict_columns' => ['idclienteproveedorlinea']],
        'dat_clientesproveedormapa' => ['conflict_columns' => ['idclientesproveedoresmapa']],
        'dat_codigoean' => ['conflict_columns' => ['idcodigo']],
        'dat_codigoindicador' => ['conflict_columns' => ['idcodigoindicador']],
        'dat_conversion' => ['conflict_columns' => ['idunidadmedida', 'idunidadmedidaconversion']],  // PK compuesta
        'dat_cuentabanccliente' => ['conflict_columns' => ['idcuentabancliente']],
        'dat_cuotasterminosdepago' => ['conflict_columns' => ['idcuota']],
        'dat_descuentosventa' => ['conflict_columns' => ['iddescuentosventa']],
        'dat_dezglozemoneda' => ['conflict_columns' => ['iddezglozemoneda']],
        'dat_documentoprim' => ['conflict_columns' => ['iddoc']],
        'dat_dpp' => ['conflict_columns' => ['iddpp']],
        'dat_ejerciciocontable' => ['conflict_columns' => ['idejercicio']],
        'dat_estructurasubsist' => ['conflict_columns' => ['idestructurasubsist']],
        'dat_fecha' => ['conflict_columns' => ['idfecha']],
        'dat_formato' => ['conflict_columns' => ['idformato']],
        'dat_formatoentidad' => ['conflict_columns' => ['idformatoentidad']],
        'dat_imagenindicador' => ['conflict_columns' => ['idimagenindicador']],
        'dat_impproducto' => ['conflict_columns' => ['idimpproducto']],
        'dat_indicadorcentrobalance' => ['conflict_columns' => ['idindicadorcentrobalance']],
        'dat_indicadorcliente' => ['conflict_columns' => ['idindicadorcliente']],
        'dat_indicadorcompartido' => ['conflict_columns' => ['idindicadorcompartido']],
        'dat_indicadorconjunto' => ['conflict_columns' => ['idindicadorconjunto']],
        'dat_indicadormodelo' => ['conflict_columns' => ['idindicador', 'idmodelo']],  // PK compuesta
        'dat_indicadorplanifcentrobalance' => ['conflict_columns' => ['idindicadorcentrobalance']],
        'dat_indicadorsustituto' => ['conflict_columns' => ['idindicador']],
        'dat_indicadorviaadquisicion' => ['conflict_columns' => ['idindicador', 'idviaadquisicion']],  // PK compuesta
        'dat_indicadorviaadquisicionorganosatisface' => ['conflict_columns' => ['idindicadorviaadquisicionorganosatisface']],
        'dat_lineaentidad' => ['conflict_columns' => ['idlineaentidad']],
        'dat_marcaentidad' => ['conflict_columns' => ['idmarcaentidad']],
        'dat_marcanaturaleza' => ['conflict_columns' => ['idmarca', 'idnaturaleza']],  // PK compuesta
        'dat_monedaentidad' => ['conflict_columns' => ['idmonedaentidad']],
        'dat_mora' => ['conflict_columns' => ['idmora']],
        'dat_nommarcamodelo' => ['conflict_columns' => ['idmarca', 'idmodelo']],  // PK compuesta
        'dat_operacionesentidad' => ['conflict_columns' => ['idoperacionesentidad']],
        'dat_parrafofiscalentidad' => ['conflict_columns' => ['idparrafofiscalentidad']],
        'dat_parteformato' => ['conflict_columns' => ['idparteformato']],
        'dat_periodoabierto' => ['conflict_columns' => ['idperiodoabierto']],
        'dat_periodocontable' => ['conflict_columns' => ['idperiodo']],
        'dat_subsistemaprecedencia' => ['conflict_columns' => ['idestructurasubsist', 'idprecedente']],  // PK compuesta
        'dat_sustitucion' => ['conflict_columns' => ['idsustitucion']],
        'dat_tablascategoria' => ['conflict_columns' => ['tabla', 'idcategoria']],  // PK compuesta
        'dat_tasa' => ['conflict_columns' => ['idtasa']],
        'dat_terminodepagoentidad' => ['conflict_columns' => ['idterminodepagoentidad']],
        'dat_tipoembalajeentidad' => ['conflict_columns' => ['idtipoembalajeentidad']],
        'dat_tipoenvaseentidad' => ['conflict_columns' => ['idtipoenvaseentidad']],
        'dat_viaadquisicionentidad' => ['conflict_columns' => ['idviaadquisicionentidad']],
        'nom_agrupacion' => ['conflict_columns' => ['idagrupacion']],
        'nom_banco' => ['conflict_columns' => ['idbanco']],
        'nom_campocontable' => ['conflict_columns' => ['idcampo']],
        'nom_camponiveleav' => ['conflict_columns' => ['idcampo']],
        'nom_categoria' => ['conflict_columns' => ['idcategoria']],
        'nom_clasificacioncontable' => ['conflict_columns' => ['idclasificacioncontable']],
        'nom_clasificador' => ['conflict_columns' => ['idclasificador']],
        'nom_clientesproveedor' => ['conflict_columns' => ['idclientesproveedores']],
        'nom_comportamiento' => ['conflict_columns' => ['idcomportamiento']],
        'nom_conceptoestructural' => ['conflict_columns' => ['idconceptoestructural']],
        'nom_conceptonivel' => ['conflict_columns' => ['idconceptonivel']],
        'nom_conceptooperacion' => ['conflict_columns' => ['idconceptooperacion']],
        'nom_contacto' => ['conflict_columns' => ['idcontacto']],
        'nom_dezglozemoneda' => ['conflict_columns' => ['iddezglozemonedas']],
        'nom_docprim' => ['conflict_columns' => ['iddocumentos']],
        'nom_dpt' => ['conflict_columns' => ['iddpt']],
        'nom_especialidad' => ['conflict_columns' => ['idespecialidad']],
        'nom_especialidadcontabilidad' => ['conflict_columns' => ['idespecialidad']],
        'nom_estadosubsistema' => ['conflict_columns' => ['idestado']],
        'nom_factorconversion' => ['conflict_columns' => ['idfactorconversion']],
        'nom_gruposubgrupo' => ['conflict_columns' => ['idgruposubgrupo']],
        'nom_gruposubgrupohoja' => ['conflict_columns' => ['idgruposubgrupo']],
        'nom_imagenindicador' => ['conflict_columns' => ['idimagen']],
        'nom_indicador' => ['conflict_columns' => ['idindicador']],
        'nom_indicadorhoja' => ['conflict_columns' => ['idindicador']],
        'nom_indicadormedicamento' => ['conflict_columns' => ['idindicador']],
        'nom_indicadorplanif' => ['conflict_columns' => ['idindicador']],
        'nom_linea' => ['conflict_columns' => ['idlinea']],
        'nom_magnitud' => ['conflict_columns' => ['idmagnitud']],
        'nom_marca' => ['conflict_columns' => ['idmarca']],
        'nom_modelo' => ['conflict_columns' => ['idmodelo']],
        'nom_modeloscontabilizacion' => ['conflict_columns' => ['idmodelo']],
        'nom_moneda' => ['conflict_columns' => ['idmoneda']],
        'nom_naturaleza' => ['conflict_columns' => ['idnaturaleza']],
        'nom_nivelestructural' => ['conflict_columns' => ['idnivelestructural']],
        'nom_nivelestructuralnomnivelestructural' => ['conflict_columns' => ['idorigen', 'iddestino']],  // PK compuesta
        'nom_operacion' => ['conflict_columns' => ['idnomoperaciones']],
        'nom_organo' => ['conflict_columns' => ['idorgano']],
        'nom_organosatisface' => ['conflict_columns' => ['idorganosatisface']],
        'nom_pais' => ['conflict_columns' => ['idpais']],
        'nom_parrafofiscal' => ['conflict_columns' => ['idparrafofiscal']],
        'nom_productoservicio' => ['conflict_columns' => ['idnomproductoservicio']],
        'nom_subsistema' => ['conflict_columns' => ['idsubsistema']],
        'nom_sucursal' => ['conflict_columns' => ['idsucursal']],
        'nom_terminosdepago' => ['conflict_columns' => ['idterminodepago']],
        'nom_tipocodigo' => ['conflict_columns' => ['idtipocodigo']],
        'nom_tipoembalaje' => ['conflict_columns' => ['idtipoembalaje']],
        'nom_tipoenvase' => ['conflict_columns' => ['idtipoenvase']],
        'nom_tipotasa' => ['conflict_columns' => ['idtipotasa']],
        'nom_unidadmedida' => ['conflict_columns' => ['idunidadmedida']],
        'nom_valorcontable' => ['conflict_columns' => ['idvalorcontable']],
        'nom_viaadquisicion' => ['conflict_columns' => ['idviaadquisicion']],
        'seg_trazamp' => ['conflict_columns' => ['id']],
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
