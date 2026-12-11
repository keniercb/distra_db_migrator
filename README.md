# API de Migración de Datos Maestros

Migración de datos desde una base de datos **master** (`distra_develop`, esquema `mod_datosmaestros`) hacia **N bases de datos destino**, para un conjunto de tablas configurable, con **log de migraciones en 3 niveles**, patrón **SOLID** y desarrollo **TDD**.

| Campo | Valor |
| --- | --- |
| Stack | PHP 8.3–8.5 · Laravel 13.x · PostgreSQL 13+ |
| Diseño | [docs/diseno_api_migracion_datos_maestros.md](docs/diseno_api_migracion_datos_maestros.md) (versión confirmada por el cliente) |
| Estrategia de sincronización | Upsert: `INSERT ... ON CONFLICT <conflict_columns> DO UPDATE` |
| Ejecución | Síncrona (el endpoint espera y devuelve el informe completo) |
| Autenticación | Ninguna (API en red interna) |

---

## 1. Requisitos

- PHP 8.3+ con extensiones `pdo_pgsql`, `mbstring`, `xml` (recomendado 8.5)
- Composer 2.x
- PostgreSQL 13+ accesible para: la BD de la API, la BD master y cada BD destino
- (Solo tests de integración) Docker con `docker compose`

> **Permisos requeridos**: el usuario de la API sobre cada destino debe ser dueño de las tablas (o superusuario) para ejecutar `ALTER TABLE ... DISABLE TRIGGER ALL` (RF-08). Sobre el master solo necesita `SELECT` (y lectura de `pg_constraint`/`information_schema`).

## 2. Instalación

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate        # crea migration_runs / migration_targets / migration_table_results
php artisan serve          # http://127.0.0.1:8000
```

Configurar en `.env`:

- `DB_*` — BD de la propia API (log de migraciones).
- `DM_MASTER_*` — conexión al master.
- `DM_DEST_<DESTINO>_*` — credenciales de cada destino (una por entrada de `config/data_migration.php`).

## 3. Configuración declarativa (RF-01: añadir = entrada de config, cero código)

`config/data_migration.php`:

- `master` — conexión y esquema del origen.
- `defaults` — `strategy`, `chunk_size` (500), `sync_sequences`, `disable_triggers`, `statement_timeout`, `concurrency_guard`.
- `destinations` — un destino = una entrada (`enabled`, `driver`, host/port/db/user/pass por `env`, `schema`). El registro de la conexión Laravel ocurre **en runtime** (`ConfigDestinationRegistry`): no hay que tocar `config/database.php`.
- `tables` — las **119 tablas con PK del esquema real**, sembradas desde `pg_constraint` del master (incluye las 8 PKs compuestas). `conflict_columns` es opcional; `depends_on` fuerza orden manual.

  **Variante llave natural (`omit_columns`)**: si en la BD destino ya existen filas con `id`s ocupados que colisionarían con los del master, puede declararse el conflicto por una llave UNIQUE no-PK y omitir el `id` del master en el `INSERT` (lo genera la secuencia destino, pre-sincronizada a `max(pk)` antes de cargar):

  ```php
  'nom_pais' => [
      'conflict_columns' => ['codigopais'], // UNIQUE en destino, NOT NULL
      'omit_columns'     => ['idpais'],     // no viaja; lo genera la secuencia destino
  ],
  ```

  Las filas nuevas entran con id destino nuevo; las existentes (misma llave natural) se actualizan conservando su id. Precondiciones: índice UNIQUE exacto sobre las `conflict_columns` en destino (se valida con fail-fast antes de cargar) y columnas `NOT NULL` (NULL rompería la paginación keyset y nunca conflictuaría). **Restricción**: solo tablas hoja — si otra tabla migrable referencia a esta por el id omitido, sus FK seguirían apuntando a los ids del master y la integridad quedaría corrupta sin error (los triggers están off durante la carga). Un re-seed con `data-migration:seed-tables` no preserva `omit_columns`: reaplicar a mano tras revisar el diff.
- `excluded` — las 4 tablas sin PK (`his_tasa`, `tmp_impproductoerror`, `tmp_indicadorexcel`, `v_idindicador`): no admiten `ON CONFLICT` (RF-12).

Regenerar el bloque `tables` desde el catálogo del master:

```bash
php artisan data-migration:seed-tables            # reescribe config (revise el diff)
php artisan data-migration:seed-tables --dry-run  # solo imprime
```

## 4. Endpoints (prefijo `/api/v1`)

| Método | Ruta | Descripción |
| --- | --- | --- |
| POST | `/api/v1/datamigrations/run` | Ejecuta la corrida síncrona y devuelve el informe completo. Payload opcional `{"destinations": [...], "tables": [...]}` (RF-09). 422 si no existen en config; 409 si hay una corrida activa sobre un destino (RF-11). |
| GET | `/api/v1/datamigrations` | Histórico paginado de corridas. |
| GET | `/api/v1/datamigrations/{id}` | Detalle 3 niveles: corrida → destinos → resultados por tabla. |
| GET | `/api/v1/datamigrations/{id}/targets/{key}` | Detalle de un destino dentro de la corrida. |
| GET | `/api/v1/datamigrations/health` | Conectividad y latencia del master y de cada destino. |

Ejemplo:

```bash
curl -X POST http://127.0.0.1:8000/api/v1/datamigrations/run \
  -H 'Content-Type: application/json' \
  -d '{"destinations": ["sucursal_oeste"], "tables": ["nom_pais", "nom_moneda"]}'
```

### 4.1 Variante CLI (artisan)

`php artisan data-migration:run` ejecuta exactamente la misma corrida que `POST /run` — mismo orquestador (SOLID-D), mismas garantías (RF-05/RF-06/RF-11) — leyendo destinos y tablas **desde la configuración** (`config/data_migration.php`):

```bash
php artisan data-migration:run                          # todos los destinos y tablas habilitadas en config
php artisan data-migration:run --destinations=sucursal_oeste,sucursal_este
php artisan data-migration:run --tables=nom_pais,nom_moneda
php artisan data-migration:run -v                        # detalle por tabla (fallidas siempre visibles)
```

Sin opciones migra todo el config; `--destinations`/`--tables` (separadas por coma) solo estrechan el alcance (RF-09), igual que el payload opcional de la API. Exit code `0` = `completed`; `1` = `completed_with_errors`/`failed` o error de config/concurrencia (mensajes limpios, sin stack trace) — ideal para cron y alertamiento. La corrida queda registrada en el log de 3 niveles con `triggered_by='artisan:data-migration:run'` para distinguirla en el histórico de las de API y del job diario. Tests: `tests/Feature/Migration/RunMigrationCommandTest.php`.

## 5. Pruebas (TDD)

> Pest se resuelve automáticamente a v5 (PHP 8.4/8.5) o v4 (PHP 8.3) según tu versión de PHP; ambas líneas soportan Laravel 13 (`pestphp/pest-plugin-laravel` ^4.1|^5.0).

```bash
vendor/bin/pest                      # unitarias + feature (sqlite en memoria; se auto-saltan las de integración)
docker compose up -d                 # postgres:13 con master sembrado + destino vacío + dm_api
vendor/bin/pest tests/Integration    # upsert real, PK compuesta, setval, triggers, pg_constraint
vendor/bin/pest --coverage           # objetivo ≥ 90 % del paquete Migration (RNF-02)
```

Variables de integración (`.env` o entorno): `INTEGRATION_MASTER_DSN`, `INTEGRATION_DEST_DSN` (formato DSN de PDO, ver `.env.example`).

## 6. Arquitectura (resumen; detalle en el diseño §4)

```
app/
├── Contracts/Migration/            # 8 contratos de dominio (SOLID-D)
├── DataTransferObjects/Migration/  # TableConfig, DestinationConfig, TableResult, MigrationReport, ...
├── Models/                         # MigrationRun → MigrationTarget → MigrationTableResult (log 3 niveles)
├── Repositories/Migration/         # PostgresSourceReader, PostgresDestinationWriter,
│   │                               # PostgresSequenceSynchronizer, CatalogDependencyResolver,
│   │                               # ConfigDestinationRegistry, EloquentMigrationLogRepository
│   └── Fakes/                      # dobles de pruebas (mismos contratos → LSP)
├── Services/Migration/             # UpsertTableMigrator (Strategy), MigrationOrchestrator
├── Support/Migration/             # TopologicalSorter (Kahn), AdvisoryLockGuard, TableConfigLoader,
│                                   # MigrationHealthChecker
├── Http/ (Controller, Request, Resources) · Providers/MigrationServiceProvider (bindings)
├── Jobs/RunScheduledMigration · Console/Commands/ (RunDataMigrationCommand,
│                                   SeedMigrationTablesCommand)
```

Puntos clave del comportamiento:

1. **Orden topológico** por las FK internas del catálogo del master (`pg_constraint`); las FK cross-schema (31, §2.2) son precondición de plataforma y no ordenan; las autorreferencias (9 árboles) se ignoran (triggers off).
2. **Transacción por tabla×destino**: `SET LOCAL statement_timeout` → `DISABLE TRIGGER ALL` (DDL transaccional) → upsert por chunks (keyset pagination, generadores) → `setval` de la secuencia → `ENABLE TRIGGER` → commit. Fallo → rollback de la tabla, corrida continúa (RF-05).
3. **Conteo insert/update por fila** con `RETURNING (xmax = 0)`; JSON native cast para `json/jsonb`.
4. **Advisory lock por destino** sobre la BD de la API; liberado en `finally`.
5. **Escalabilidad**: nuevo destino o tabla = entrada de config; nueva estrategia = nueva implementación de `TableMigratorInterface` + binding.

## 7. Operación

- Corrida manual por CLI sin HTTP: `php artisan data-migration:run` (§4.1) — sin los timeouts de PHP-FPM/reverse proxy del modo API.
- Ejecución síncrona dentro de una petición HTTP: dimensionar `max_execution_time`, `request_terminate_timeout` (PHP-FPM) y el timeout del reverse proxy según el volumen (riesgo #1 del diseño §10). Ampliar `chunk_size` si procede.
- El job programado diario (§8) reenvuelve el mismo `MigrationOrchestratorInterface` sin refactor (§4.7 del diseño).
- El upsert **no elimina** filas huérfanas del destino (decisión del cliente; contadores origen/destino evidencian divergencias).

## 8. Job programado diario (00:00)

`App\Jobs\RunScheduledMigration` ejecuta una corrida completa cada día a las **00:00** reenvulviendo el mismo orquestador de la API (§4.7 del diseño). Los **parámetros se especifican dentro del job** (constantes `DEFAULT_*` en `app/Jobs/RunScheduledMigration.php`):

| Parámetro | Valor por defecto | Significado |
| --- | --- | --- |
| `DEFAULT_DESTINATIONS` | `['sucursal_oeste', 'sucursal_este']` | Claves de `config/data_migration.php`; `null` = todos los habilitados. |
| `DEFAULT_TABLES` | `null` | `null` = las 119 tablas habilitadas; o una lista (`['nom_pais', ...]`). |
| `DEFAULT_TRIGGER` | `schedule:daily-00:00` | Se persiste en `migration_runs.triggered_by` (RF-06). |

El horario se registra en `routes/console.php`: `dailyAt(config('data_migration.schedule.time'))` con `timezone` (`America/Caracas` por defecto), `withoutOverlapping` + `onOneServer` y un interruptor `DM_SCHEDULE_ENABLED`. Despliegue:

```bash
# Producción: cron por minuto del scheduler (crontab -e)
* * * * * cd /ruta/al/proyecto && php artisan schedule:run >> /dev/null 2>&1

# Desarrollo (proceso en primer plano)
php artisan schedule:work

# Disparo manual con otros parámetros (los del job quedan como default)
php artisan tinker --execute="App\Jobs\RunScheduledMigration::dispatch(['sucursal_este'], ['nom_pais']);"
```

Modos de ejecución (`.env`):

- **`QUEUE_CONNECTION=sync` (recomendado)**: el job corre inline dentro de `schedule:run`; no se necesita worker.
- **Cola dedicada**: `QUEUE_CONNECTION=database` y un worker con `php artisan queue:work --queue=data-migration --timeout=0` (el job define `timeout=14400` s como tope).

Observabilidad y garantías:

- `CACHE_STORE` debe soportar **locks** (`database`/`redis`/`memcached`; `file` NO) para `withoutOverlapping`/`onOneServer`.
- Log de la corrida completo en las 3 tablas (RF-06) con `triggered_by='schedule:daily-00:00'`; trazas de operación en `storage/logs/data-migration.log` (canal `data-migration`, 14 días).
- Si la corrida termina con tablas fallidas (RF-05: continúa tabla a tabla) o falla entera, el job se marca **fallido** (`failed_jobs`, `ScheduledMigrationIncompleteException`) para alertamiento.
- El advisory lock por destino (RF-11) evita solapar la corrida diaria con una manual sobre el mismo destino (409).
- Tests: `tests/Unit/Migration/RunScheduledMigrationTest.php` y `tests/Feature/Migration/ScheduleRegistrationTest.php` (expresión `0 0 * * *`).

## 9. Entregas del hito de implementación

- Código de la API (este repositorio) con suite Pest: unitaria (~fakes), feature e integración PostgreSQL 13 (docker/pgsql-init con subesquema real del dump).
- Config sembrado con las 119 tablas reales y sus PKs (incluidas las 8 compuestas).
- `docker-compose.yml` con `postgres:13` para la suite de integración.
