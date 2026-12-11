# Diseño Técnico — API de Migración de Datos Maestros

| Campo | Valor |
| --- | --- |
| **Proyecto** | API de migración de datos maestros (master → N bases de datos destino) |
| **Stack** | PHP 8.5 · Laravel 13.x (última estable, marzo 2026) · PostgreSQL 13+ |
| **Origen de datos** | Base de datos `distra_develop`, esquema `mod_datosmaestros` (script `mod_datosmaestros.sql`) |
| **Versión del documento** | 1.1 — 06/12/2026 |
| **Autor** | Desarrollador Senior (PHP 8.5 / Laravel) |
| **Estado** | **Diseño confirmado por el cliente — implementación TDD (M1–M5) entregada en `migracion-datos-maestros/`** |

---

## 1. Introducción, objetivo y alcance

El sistema corporativo mantiene los **datos maestros** (países, monedas, indicadores, marcas, modelos, unidades de medida, términos de pago, etc.) en una base de datos **master** (`distra_develop`, esquema `mod_datosmaestros`). Diversas bases de datos **destino** —típicamente una por sucursal o entidad— necesitan recibir esos datos de forma repetible, trazable y configurable.

Se diseña una **API REST en Laravel** que:

1. Migra datos desde la base master hacia **varias bases de datos destino**, para un **conjunto de tablas**.
2. Define **bases de datos y tablas exclusivamente por configuración** (`config/data_migration.php`): añadir un destino o una tabla no requiere cambiar código (escalabilidad sin despliegues de código).
3. Registra un **log detallado de migraciones** en tres niveles (corrida → destino → tabla), con resultados y estadísticas por tabla, consultable por la propia API.
4. Aplica el patrón **SOLID** y su desarrollo es guiado por **TDD** (red–green–refactor).

**Decisiones de diseño acordadas con el cliente:** estrategia de sincronización **upsert** (`INSERT ... ON CONFLICT DO UPDATE`), ejecución **síncrona** (el endpoint espera y devuelve el informe completo), **sin autenticación** (API en red interna), documento en español con **identificadores de código en inglés**, diagramas **Mermaid** embebidos.

**Fuera de alcance de esta fase:** implementación del código, migración de DDL (los destinos ya poseen el esquema), purge de filas huérfanas y ejecución asíncrona por colas (documentados como extensión futura en §4.7 y §10).

### 1.1 Glosario mínimo

| Término | Definición |
| --- | --- |
| **Master** | Base de datos PostgreSQL origen de los datos (`distra_develop`). |
| **Destino (destination)** | Base de datos PostgreSQL receptora de los datos; se identifica por una clave (`destination_key`). |
| **Corrida (run)** | Una ejecución completa de la migración: N destinos × M tablas. |
| **Upsert** | `INSERT ... ON CONFLICT (pk) DO UPDATE`: inserta filas nuevas y actualiza las existentes; no elimina filas. |
| **Chunk** | Lote de filas procesadas por transacción (por defecto 500). |

---

## 2. Análisis del esquema origen (`mod_datosmaestros`)

El script analizado (Navicat, 9.555 líneas) corresponde a PostgreSQL 13 y define el módulo de datos maestros de un sistema integral. Hallazgos relevantes para el diseño:

### 2.1 Inventario de objetos

| Tipo de objeto | Cantidad | Detalle |
| --- | --- | --- |
| Tablas | **123** | 56 `dat_*` (datos operativos) · 52 `nom_*` (nomencladores/catálogos) · 10 `conf_*` (configuración) · 2 `tmp_*` · 1 `seg_trazamp` · 1 `his_tasa` · 1 `v_idindicador` (tabla auxiliar) |
| Secuencias | **112** | `sec_*`, rangos deliberadamente segmentados (p. ej. 9900000000–9999999999) |
| Claves primarias | **119** | 111 simples + **8 compuestas**, todas `numeric(19,0)` |
| Tablas **sin PK** | **4** | `his_tasa`, `tmp_impproductoerror`, `tmp_indicadorexcel`, `v_idindicador` |
| Claves foráneas | **177** | **146 internas** + **31 hacia otros esquemas** |
| Triggers | **26** | Insert/update/delete sobre árboles y normalización de campos |
| Funciones plpgsql | ~100 | `f_*` y `ft_*`, incluida `chequear()` (bloqueo optimista sobre columna `version`, p. ej. `dat_documentoprim`) |
| Tipos compuestos | 3 | `td_contacto`, `td_listarindicadores`, `td_sustituto` |
| Columna JSON | sí | `conf_modeloscontabilizacion.configuracion` (`json`) |

### 2.2 Dependencias externas (FKs hacia otros esquemas)

31 claves foráneas del esquema apuntan a objetos **fuera** de `mod_datosmaestros`:

| Esquema externo | FKs | Tablas referenciadas |
| --- | --- | --- |
| `mod_estructuracomp` | 21 | `nom_filaestruc` (columna `idestructuracomun`, muy recurrente) |
| `mod_seguridad` | 6 | `seg_usuario`, `dat_funcionalidad` |
| `mod_contabilidad` | 2 | `nom_cuenta`, `conf_apertura` |
| `mod_crmcontratacion` | 1 | `nom_tipolinea` |
| `mod_logfarmacia` | 1 | `nom_forma` |

### 2.3 Árboles (autorreferencias)

Nueve tablas se autorreferencian vía columna `idpadre`: `nom_dpt`, `nom_especialidad`, `nom_especialidadcontabilidad`, `nom_gruposubgrupo`, `nom_indicador`, `nom_naturaleza`, `nom_organosatisface`, `nom_parrafofiscal` (FK `DEFERRABLE INITIALLY DEFERRED`) y `dat_formato` (`idformatopadre`). Además existen múltiples reglas `ON DELETE CASCADE` (p. ej. `conf_asientoscontables → conf_modeloscontabilizacion`).

### 2.4 Implicaciones directas sobre el diseño de la migración

| Hallazgo | Implicación |
| --- | --- |
| PKs `numeric(19,0)` con 112 secuencias `sec_*` | Tras cada upsert hay que **realinear las secuencias** del destino (`setval` al `max(pk)`), o las inserciones posteriores de la app destino colisionarán. |
| 8 PKs compuestas (p. ej. `dat_marcanaturaleza (idmarca, idnaturaleza)`) | El *conflict target* del upsert debe soportar **múltiples columnas**: `ON CONFLICT (a, b)`. |
| 4 tablas sin PK | No admiten `ON CONFLICT`: quedan **excluidas por defecto** del conjunto migrable (config `excluded`). |
| 31 FKs cross-schema | **Precondición de plataforma**: los esquemas externos ya existen en los destinos con las filas referenciadas. La API debe validar/reportar referencias no resueltas (warnings), no romper. |
| 9 autorreferencias (padres/hijos) | Durante la carga conviene **deshabilitar triggers y RI** (`ALTER TABLE ... DISABLE TRIGGER ALL`) dentro de la transacción, evitando violaciones de orden padre→hijo. |
| 26 triggers + ~100 funciones en destinos | Sin deshabilitar triggers, la carga dispararía lógica de negocio (reordenaciones de árbol, `chequear()` que lanza `CONCURRENCE RESTRICTION` en updates). |
| Orden entre tablas | Las 146 FKs internas obligan a un **orden topológico** (p. ej. `nom_pais` → `nom_moneda` → `dat_monedaentidad`). Se resuelve desde el catálogo del propio master, no a mano. |
| Columna JSON | El writer debe castear valores JSON nativamente. |

---

## 3. Requisitos

### 3.1 Requisitos funcionales (RF)

| ID | Requisito |
| --- | --- |
| RF-01 | La API debe leer **de configuración** la conexión master, la lista de bases de datos destino y la lista de tablas a migrar. Añadir/quitar destinos o tablas **no debe requerir cambios de código**. |
| RF-02 | Debe migrar datos desde el master hacia cada destino habilitado en modo **upsert** (`INSERT ... ON CONFLICT <conflict_columns> DO UPDATE`), usando como conflict target la PK del origen (resuelta desde el catálogo) o las columnas declaradas en config. |
| RF-03 | Debe resolver **automáticamente el orden de migración** según las FKs internas del catálogo del master (orden topológico), con `depends_on` manual opcional por tabla. |
| RF-04 | Debe registrar un **log de migraciones en 3 niveles**: corrida (`migration_runs`), destino (`migration_targets`) y tabla×destino (`migration_table_results`), con filas leídas/insertadas/actualizadas, duración, estado y mensaje de error. |
| RF-05 | Un fallo en un destino o tabla **no aborta** el resto de la corrida; la corrida termina en `completed_with_errors` o `failed` según corresponda. |
| RF-06 | Debe exponer endpoints para: **ejecutar** una corrida (síncrona, con informe completo en la respuesta), **listar** el histórico, **ver el detalle** de una corrida y de un destino, y **verificar conectividad** (health) de master y destinos. |
| RF-07 | Tras el upsert de cada tabla debe **sincronizar la secuencia** asociada a la PK en el destino (`setval` al máximo insertado). |
| RF-08 | Debe **deshabilitar los triggers** de la tabla destino durante la carga (y restaurarlos al final), dentro de la misma transacción. |
| RF-09 | La petición de ejecución debe aceptar **filtros opcionales** por subconjunto de destinos y/o tablas. |
| RF-10 | La migración debe ser **idempotente**: re-ejecutar produce el mismo estado final sin duplicados. |
| RF-11 | Debe **impedir corridas concurrentes** sobre el mismo destino (advisory lock de PostgreSQL), rechazando con `409 Conflict`. |
| RF-12 | Las tablas sin PK (`his_tasa`, `tmp_impproductoerror`, `tmp_indicadorexcel`, `v_idindicador`) quedan excluidas por defecto y documentadas en `excluded`. |

### 3.2 Requisitos no funcionales (RNF)

| ID | Requisito |
| --- | --- |
| RNF-01 | **SOLID**: capas desacopladas por contratos (§4.4 detalla el mapeo principio → componente). |
| RNF-02 | **TDD**: desarrollo red–green–refactor; cobertura del paquete `App\*\Migration` ≥ 90 %. |
| RNF-03 | **Memoria acotada**: lectura por chunks con generadores (lazy) — el consumo no crece con el tamaño de la tabla. |
| RNF-04 | **Escalabilidad horizontal de la migración**: N destinos × M tablas definidos en config; nada de hard-code. |
| RNF-05 | **Atomicidad por tabla**: una transacción por tabla×destino (disable triggers → chunks → enable triggers → setval → commit); el fallo hace rollback de esa tabla y se registra. |
| RNF-06 | **Observabilidad**: duración y contadores por tabla/destino/corrida; eventos (warnings) en JSONB. |
| RNF-07 | **Sin autenticación** (red interna), con validación estricta de entrada vía FormRequest. |
| RNF-08 | Compatibilidad **PostgreSQL 13+** (origen y destinos). |
| RNF-09 | API REST JSON versionada bajo `/api/v1`. |
| RNF-10 | Identificadores de código/tablas/endpoints **en inglés**; documentación en español. |

### 3.3 Supuestos y restricciones

- Las bases destino **ya poseen el DDL** del esquema (tablas, secuencias, tipos, funciones, triggers); la API migra **solo datos**.
- Los esquemas externos referenciados (§2.2) **ya existen en los destinos** con las filas referenciadas (precondición de plataforma).
- Credenciales de bases de datos **por variables de entorno** (12-factor), jamás en el repositorio.
- Ejecución síncrona dentro de una petición HTTP: los límites `max_execution_time`, `request_terminate_timeout` (PHP-FPM) y timeout del reverse proxy deben dimensionarse según el volumen (§10).

---

## 4. Arquitectura

### 4.1 Visión general

Arquitectura en capas con **inversión de dependencias**: la orquestación (capa de aplicación) depende exclusivamente de **contratos** (interfaces); las implementaciones PostgreSQL viven en la capa de infraestructura y se enlazan en el contenedor de servicios (`MigrationServiceProvider`). El flujo es síncrono: el controller invoca al orquestador y devuelve el informe consolidado.

```mermaid
flowchart LR
    subgraph HTTP["Capa HTTP (síncrona)"]
        CTRL["MigrationController + RunMigrationRequest"]
        RSC["API Resources (JSON)"]
    end
    subgraph APP["Capa de aplicación"]
        ORCH["MigrationOrchestrator"]
        DR["CatalogDependencyResolver"]
        REG["ConfigDestinationRegistry"]
    end
    subgraph CON["Contratos (interfaces de dominio)"]
        ISRC["SourceReaderInterface"]
        IDST["DestinationWriterInterface"]
        ITM["TableMigratorInterface"]
        ILOG["MigrationLogRepositoryInterface"]
        ISEQ["SequenceSynchronizerInterface"]
    end
    subgraph INFRA["Infraestructura PostgreSQL"]
        SR["PostgresSourceReader"]
        DW["PostgresDestinationWriter"]
        TM["UpsertTableMigrator"]
        LR["EloquentMigrationLogRepository"]
        SS["PostgresSequenceSynchronizer"]
    end
    MASTER[("BD master")]
    DEST1[("BD destino 1")]
    DESTN[("BD destino N")]
    LOGDB[("BD de la API: log de migraciones")]

    CTRL --> ORCH
    CTRL --> RSC
    ORCH --> DR
    ORCH --> REG
    ORCH --> ITM
    ORCH --> ILOG
    TM --> ISRC
    TM --> IDST
    TM --> ISEQ
    SR --> MASTER
    DW --> DEST1
    DW --> DESTN
    LR --> LOGDB
```

### 4.2 Contratos (interfaces) e implementaciones

```php
<?php

namespace App\Contracts\Migration;

use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\MigrationReport;
use App\DataTransferObjects\Migration\MigrationRequest;
use App\DataTransferObjects\Migration\TableConfig;
use App\DataTransferObjects\Migration\TableResult;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use Generator;

interface SourceReaderInterface
{
    /** Lee la tabla del master por chunks ordenados por la PK (keyset pagination). */
    public function readChunks(TableConfig $table, int $chunkSize): Generator;
}

interface DestinationWriterInterface
{
    /** Ejecuta el upsert de un chunk. Devuelve estadísticas del lote. */
    public function upsertChunk(TableConfig $table, DestinationConfig $destination, array $rows): ChunkStats;

    /** Verifica que la tabla destino existe y es compatible con la del origen. */
    public function assertTableExists(TableConfig $table, DestinationConfig $destination): void;

    /** Deshabilita/habilita triggers de la tabla (incluye RI) dentro de la transacción. */
    public function disableTriggers(TableConfig $table, DestinationConfig $destination): void;

    public function enableTriggers(TableConfig $table, DestinationConfig $destination): void;
}

interface SequenceSynchronizerInterface
{
    /** Realinea la secuencia de la PK del destino con el máximo valor insertado. */
    public function synchronize(TableConfig $table, DestinationConfig $destination): void;
}

interface DependencyResolverInterface
{
    /** Devuelve las tablas ordenadas topológicamente según las FK del catálogo origen. */
    public function resolveOrder(array $tables): array;
}

interface DestinationRegistryInterface
{
    /** @return array<string, DestinationConfig> destinos habilitados desde config. */
    public function enabled(): array;

    public function get(string $key): DestinationConfig;
}

interface TableMigratorInterface
{
    /** Migra una tabla hacia un destino. Estrategia: upsert. */
    public function migrate(TableConfig $table, DestinationConfig $destination): TableResult;
}

interface MigrationOrchestratorInterface
{
    /** Ejecuta la corrida completa (destinos × tablas) y devuelve el informe. */
    public function run(MigrationRequest $request): MigrationReport;
}

interface MigrationLogRepositoryInterface
{
    public function startRun(MigrationRequest $request): MigrationRun;

    public function startTarget(MigrationRun $run, DestinationConfig $destination): MigrationTarget;

    public function recordTableResult(MigrationRun $run, MigrationTarget $target, TableResult $result): void;

    public function finishTarget(MigrationTarget $target, array $summary): void;

    public function finishRun(MigrationRun $run, array $summary): MigrationReport;
}
```

**DTOs de la capa de aplicación** (inmutables, con `fromArray`/`toArray`): `TableConfig`, `DestinationConfig`, `MigrationRequest`, `ChunkStats`, `TableResult`, `TargetSummary`, `RunSummary`, `MigrationReport`.

**Bindings (MigrationServiceProvider):**

```php
$this->app->bind(SourceReaderInterface::class,       PostgresSourceReader::class);
$this->app->bind(DestinationWriterInterface::class, PostgresDestinationWriter::class);
$this->app->bind(SequenceSynchronizerInterface::class, PostgresSequenceSynchronizer::class);
$this->app->bind(DependencyResolverInterface::class,  CatalogDependencyResolver::class);
$this->app->bind(DestinationRegistryInterface::class, ConfigDestinationRegistry::class);
$this->app->bind(TableMigratorInterface::class,        UpsertTableMigrator::class);
$this->app->bind(MigrationOrchestratorInterface::class, MigrationOrchestrator::class);
$this->app->bind(MigrationLogRepositoryInterface::class, EloquentMigrationLogRepository::class);
```

### 4.3 Flujo de ejecución de una corrida

```mermaid
sequenceDiagram
    autonumber
    participant C as Cliente HTTP
    participant CT as MigrationController
    participant OR as MigrationOrchestrator
    participant DR as DependencyResolver
    participant TM as UpsertTableMigrator
    participant W as DestinationWriter
    participant LG as MigrationLogRepository

    C->>CT: POST /api/v1/datamigrations/run
    CT->>OR: run(MigrationRequest)
    OR->>LG: startRun(destinos, tablas)
    OR->>DR: orden topologico por FKs del master
    loop Por cada destino habilitado
        OR->>LG: startTarget(destino)
        loop Por cada tabla en orden
            OR->>TM: migrate(tabla, destino)
            TM->>W: transaccion: DISABLE TRIGGER ALL
            TM->>W: upsertChunk(...) por chunks de 500
            TM->>W: setval(secuencia, max(pk)) + ENABLE TRIGGER
            TM-->>OR: TableResult(estado, filas, duracion)
            OR->>LG: recordTableResult(...)
        end
        OR->>LG: finishTarget(destino, resumen)
    end
    OR->>LG: finishRun(run, totales)
    OR-->>CT: MigrationReport
    CT-->>C: 200 OK (informe completo en JSON)
```

**Algoritmo del orquestador:** valida destinos/tablas solicitados → adquiere advisory locks por destino (si falla alguno → `409` sin iniciar) → `startRun` → por cada destino: `startTarget`, por cada tabla en orden: `migrate` y `recordTableResult`; los fallos de tabla se capturan y registran sin cortar la corrida → `finishTarget` → `finishRun` → informe consolidado.

**Algoritmo del migrador de tabla (upsert):** `assertTableExists` → transacción sobre el destino: `disableTriggers` → lectura por chunks con generador (keyset por conflict columns) → `upsertChunk` acumulando stats → `synchronize` (secuencia) → `enableTriggers` → commit. Cualquier excepción produce rollback de la tabla, `TableResult` con estado `failed` y el error registrado.

Ejemplo real del upsert ejecutado por chunk (tabla `nom_pais` del dump):

```sql
INSERT INTO "mod_datosmaestros"."nom_pais"
    ("idpais", "nombrepais", "codigopais", "siglas", "fechafin", "fechainicio", "nacionalidad")
VALUES
    (1, 'Cuba',   'CUB', 'CU', NULL, '2026-01-01', 'Cubana'),
    (2, 'Mexico', 'MEX', 'MX', NULL, '2026-01-01', 'Mexicana')
ON CONFLICT ("idpais") DO UPDATE SET
    "nombrepais"   = EXCLUDED."nombrepais",
    "codigopais"   = EXCLUDED."codigopais",
    "siglas"       = EXCLUDED."siglas",
    "fechafin"     = EXCLUDED."fechafin",
    "fechainicio"  = EXCLUDED."fechainicio",
    "nacionalidad" = EXCLUDED."nacionalidad";
```

### 4.4 Aplicación de SOLID

| Principio | Aplicación concreta |
| --- | --- |
| **S** — Responsabilidad única | `PostgresSourceReader` solo lee; `PostgresDestinationWriter` solo escribe; `CatalogDependencyResolver` solo calcula el orden; `MigrationOrchestrator` solo coordina; `EloquentMigrationLogRepository` solo persiste el log; `PostgresSequenceSynchronizer` solo realinea secuencias. |
| **O** — Abierto/cerrado | Nuevas estrategias (`SnapshotTableMigrator` = truncate+insert) o nuevos motores (`MysqlDestinationWriter`) se agregan como **nuevas implementaciones de contratos** + un binding nuevo; el orquestador no se modifica. |
| **L** — Sustitución de Liskov | Toda implementación cumple la semántica del contrato; los fakes/spies de los tests (que implementan los mismos contratos) demuestran la sustituibilidad. |
| **I** — Segregación de interfaces | 8 contratos pequeños y focalizados en lugar de una interfaz-dios; el migrador no conoce el log; el orquestador no conoce SQL. |
| **D** — Inversión de dependencias | La capa de aplicación depende de abstracciones; las implementaciones concretas se resuelven en el contenedor (`MigrationServiceProvider`), lo que además hace trivial su reemplazo en tests. |

### 4.5 Patrones aplicados

- **Strategy:** `TableMigratorInterface` con `UpsertTableMigrator` como estrategia por defecto (selección por config `strategy`).
- **Repository:** acceso a datos de origen y del log tras contratos.
- **DTO / Value Objects:** configuración y resultados viajan tipificados, sin arrays sueltos.
- **Adapter:** `PostgresDestinationWriter` adapta PDO/Laravel DB al contrato agnóstico de motor.
- **Factory:** `DestinationRegistry` materializa `DestinationConfig` desde config y registra la conexión dinámicamente en runtime (`DatabaseConnectionFactory`), sin editar `config/database.php`.

### 4.6 Transacciones y manejo de errores

- **Por tabla×destino:** una transacción única que envuelve triggers-off → chunks → setval → triggers-on. `ALTER TABLE ... DISABLE TRIGGER ALL` es DDL transaccional en PostgreSQL: si la transacción aborta, los triggers quedan como estaban.
- **Por destino:** `try/catch` alrededor del bucle de tablas; el destino pasa a `completed_with_errors` o `failed` y la corrida continúa con el siguiente destino.
- **Por corrida:** totales acumulados; el informe final refleja `completed`, `completed_with_errors` o `failed`.
- El advisory lock por destino se libera en `finally`.

### 4.7 Escalabilidad y puntos de extensión

- **Nuevos destinos / tablas:** entradas de config (§6). Cero código.
- **Nueva estrategia de sincronización:** nueva clase que implemente `TableMigratorInterface` + binding.
- **Ejecución asíncrona futura:** un Job de cola puede envolver **el mismo** `MigrationOrchestratorInterface` (el log ya es persistente, así que el estado sería consultable por `GET /datamigrations`); no se refactoriza nada del dominio.
- **Volúmenes grandes:** keyset pagination + chunks mantiene memoria O(chunk) y permite subir `chunk_size` por config.

---

## 5. Modelo de datos de la API (log de migraciones)

Las tres tablas del log viven en la **base de datos de la propia API** (conexión default). Diseño normalizado en tres niveles, alineado con RF-04.

```mermaid
erDiagram
    migration_runs ||--o{ migration_targets : "genera"
    migration_targets ||--o{ migration_table_results : "detalla"

    migration_runs {
        bigint id PK
        uuid uuid UK
        varchar status
        varchar triggered_by
        jsonb request_payload
        int destinations_planned
        int tables_planned
        bigint total_rows_read
        bigint total_rows_inserted
        bigint total_rows_updated
        timestamptz started_at
        timestamptz finished_at
        bigint duration_ms
    }
    migration_targets {
        bigint id PK
        bigint migration_run_id FK
        varchar destination_key UK
        varchar status
        int tables_ok
        int tables_failed
        bigint rows_inserted
        bigint rows_updated
        text error_message
        bigint duration_ms
    }
    migration_table_results {
        bigint id PK
        bigint migration_run_id FK
        bigint migration_target_id FK
        varchar table_name
        varchar strategy
        varchar status
        bigint rows_read
        bigint rows_inserted
        bigint rows_updated
        int chunks_processed
        bigint duration_ms
        text error_message
        jsonb events
    }
```

### 5.1 DDL (PostgreSQL)

```sql
-- Corrida de una migración
CREATE TABLE migration_runs (
    id                   BIGSERIAL PRIMARY KEY,
    uuid                 UUID        NOT NULL DEFAULT gen_random_uuid(),
    status               VARCHAR(24) NOT NULL DEFAULT 'pending',
    triggered_by         VARCHAR(120),
    request_payload      JSONB       NOT NULL DEFAULT '{}'::jsonb,
    destinations_planned INT         NOT NULL DEFAULT 0,
    tables_planned       INT         NOT NULL DEFAULT 0,
    total_rows_read      BIGINT      NOT NULL DEFAULT 0,
    total_rows_inserted  BIGINT      NOT NULL DEFAULT 0,
    total_rows_updated   BIGINT      NOT NULL DEFAULT 0,
    started_at           TIMESTAMPTZ,
    finished_at          TIMESTAMPTZ,
    duration_ms          BIGINT,
    created_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
    CONSTRAINT chk_run_status CHECK (status IN
        ('pending','running','completed','completed_with_errors','failed'))
);
CREATE INDEX idx_migration_runs_started ON migration_runs (started_at DESC);

-- Resultado por base de datos destino dentro de la corrida
CREATE TABLE migration_targets (
    id               BIGSERIAL PRIMARY KEY,
    migration_run_id BIGINT      NOT NULL REFERENCES migration_runs(id) ON DELETE CASCADE,
    destination_key  VARCHAR(64) NOT NULL,
    connection_name  VARCHAR(64) NOT NULL,
    schema_name      VARCHAR(64) NOT NULL,
    status           VARCHAR(24) NOT NULL DEFAULT 'pending',
    tables_ok        INT         NOT NULL DEFAULT 0,
    tables_failed    INT         NOT NULL DEFAULT 0,
    rows_inserted    BIGINT      NOT NULL DEFAULT 0,
    rows_updated     BIGINT      NOT NULL DEFAULT 0,
    error_message    TEXT,
    started_at       TIMESTAMPTZ,
    finished_at      TIMESTAMPTZ,
    duration_ms      BIGINT,
    CONSTRAINT uq_target_per_run UNIQUE (migration_run_id, destination_key),
    CONSTRAINT chk_target_status CHECK (status IN
        ('pending','running','completed','completed_with_errors','failed'))
);
CREATE INDEX idx_migration_targets_run ON migration_targets (migration_run_id);

-- Resultado por tabla dentro de un destino (el detalle fino del log)
CREATE TABLE migration_table_results (
    id                  BIGSERIAL PRIMARY KEY,
    migration_run_id    BIGINT       NOT NULL REFERENCES migration_runs(id) ON DELETE CASCADE,
    migration_target_id BIGINT       NOT NULL REFERENCES migration_targets(id) ON DELETE CASCADE,
    table_name          VARCHAR(64)  NOT NULL,
    strategy            VARCHAR(24)  NOT NULL DEFAULT 'upsert',
    status              VARCHAR(24)  NOT NULL DEFAULT 'pending',
    rows_read           BIGINT       NOT NULL DEFAULT 0,
    rows_inserted       BIGINT       NOT NULL DEFAULT 0,
    rows_updated        BIGINT       NOT NULL DEFAULT 0,
    chunks_processed    INT          NOT NULL DEFAULT 0,
    duration_ms         BIGINT,
    error_message       TEXT,
    events              JSONB        NOT NULL DEFAULT '[]'::jsonb,
    started_at          TIMESTAMPTZ,
    finished_at         TIMESTAMPTZ,
    CONSTRAINT uq_result_per_target UNIQUE (migration_target_id, table_name),
    CONSTRAINT chk_result_status CHECK (status IN
        ('pending','running','ok','failed','skipped'))
);
CREATE INDEX idx_results_run_table ON migration_table_results (migration_run_id, table_name);
```

### 5.2 Ciclo de vida de estados

```mermaid
stateDiagram-v2
    [*] --> pending: POST /run aceptado
    pending --> running: startRun
    running --> completed: todos los destinos OK
    running --> completed_with_errors: fallo parcial de tablas o destinos
    running --> failed: error general no recuperable
    completed --> [*]
    completed_with_errors --> [*]
    failed --> [*]
```

`migration_table_results.status`: `pending → running → ok | failed | skipped` (skipped: tabla ausente en el destino o excluida).

### 5.3 Consulta típica: "detalle de una migración"

```sql
SELECT t.destination_key,
       r.table_name,
       r.status,
       r.rows_read, r.rows_inserted, r.rows_updated,
       r.duration_ms, r.error_message
FROM migration_table_results r
JOIN migration_targets t ON t.id = r.migration_target_id
WHERE r.migration_run_id = 42
ORDER BY t.destination_key, r.table_name;
```

Modelos Eloquent: `MigrationRun` (hasMany targets), `MigrationTarget` (belongsTo run, hasMany results), `MigrationTableResult` (belongsTo target y run). `events` JSONB acumula avisos (p. ej. referencias cross-schema no encontradas en el destino), cada uno con `level`, `code`, `message`.

---

## 6. Configuración declarativa (`config/data_migration.php`)

```php
<?php

return [

    'master' => [
        'connection' => env('DM_MASTER_CONNECTION', 'pgsql_master'),
        'schema'     => env('DM_MASTER_SCHEMA', 'mod_datosmaestros'),
    ],

    'defaults' => [
        'strategy'          => 'upsert',   // INSERT ... ON CONFLICT DO UPDATE
        'chunk_size'        => 500,        // filas por lote
        'sync_sequences'    => true,       // setval tras el upsert
        'disable_triggers'  => true,       // dentro de la transaccion de tabla
        'statement_timeout' => 300000,     // ms por sentencia
        'concurrency_guard' => true,       // advisory lock por destino
    ],

    // ESCALABILIDAD: anadir una BD destino = una entrada aqui (sin codigo).
    'destinations' => [
        'sucursal_oeste' => [
            'enabled'  => true,
            'driver'   => 'pgsql',
            'host'     => env('DM_DEST_OESTE_HOST'),
            'port'     => env('DM_DEST_OESTE_PORT', 5432),
            'database' => env('DM_DEST_OESTE_DB'),
            'username' => env('DM_DEST_OESTE_USER'),
            'password' => env('DM_DEST_OESTE_PASS'),
            'schema'   => 'mod_datosmaestros',
        ],
        'sucursal_este' => [
            'enabled'  => true,
            'driver'   => 'pgsql',
            'host'     => env('DM_DEST_ESTE_HOST'),
            'port'     => env('DM_DEST_ESTE_PORT', 5432),
            'database' => env('DM_DEST_ESTE_DB'),
            'username' => env('DM_DEST_ESTE_USER'),
            'password' => env('DM_DEST_ESTE_PASS'),
            'schema'   => 'mod_datosmaestros',
        ],
        // 'sucursal_norte' => [...],   // proximos destinos
    ],

    // ESCALABILIDAD: anadir/excluir una tabla = una entrada aqui.
    // 'conflict_columns' es OPCIONAL: por defecto se resuelve la PK
    // desde el catalogo del master (pg_constraint), incluidas las 8 compuestas.
    'tables' => [
        'nom_pais'                      => ['conflict_columns' => ['idpais']],
        'nom_subsistema'                => ['conflict_columns' => ['idsubsistema']],
        'nom_magnitud'                  => ['conflict_columns' => ['idmagnitud']],
        'nom_unidadmedida'              => ['conflict_columns' => ['idunidadmedida']],
        'nom_moneda'                    => ['conflict_columns' => ['idmoneda']],
        'nom_indicador'                 => ['conflict_columns' => ['idindicador']],
        'dat_formato'                   => ['conflict_columns' => ['idformato']],
        // PK compuesta: el conflict target admite varias columnas
        'dat_indicadorviaadquisicion'  => ['conflict_columns' => ['idindicador', 'idviaadquisicion']],
        'dat_marcanaturaleza'           => ['conflict_columns' => ['idmarca', 'idnaturaleza']],
        // ... resto de tablas con PK del esquema
    ],

    // Tablas SIN PK: no admiten ON CONFLICT; excluidas por defecto (RF-12).
    'excluded' => ['his_tasa', 'tmp_impproductoerror', 'tmp_indicadorexcel', 'v_idindicador'],
];
```

Notas de diseño:

- `ConfigDestinationRegistry` registra en runtime cada destino como conexión Laravel (`DatabaseConnectionFactory`), de modo que **no** hay que tocar `config/database.php` por cada destino.
- `depends_on: []` opcional por tabla para forzar orden manual cuando el negocio lo requiera (la resolución automática por FK es el default).
- El listado completo de tablas con PK del esquema (119) puede sembrarse desde el propio catálogo del master en el hito M3.
- **Variante llave natural (`omit_columns`)**: una tabla puede declarar el conflict target sobre una llave UNIQUE no-PK y listar en `omit_columns` las columnas que no viajan desde el master (típicamente el `id`), para cuando el destino ya tiene filas con ids que colisionarían con los del master. Las inserciones reciben el id de la secuencia destino (pre-sincronizada al `max(pk)` antes de cargar) y las actualizaciones conservan el id destino existente. Precondiciones: UNIQUE exacto `NOT NULL` sobre las conflict columns en destino (validado fail-fast) y que ninguna otra tabla migrable referencie a esta por el id omitido (solo tablas hoja: con hijas, las FK quedarían apuntando a ids del master). El re-seed con `data-migration:seed-tables` no preserva estas entradas manuales.

---

## 7. Especificación de la API REST

Prefijo: `/api/v1`. Sin autenticación (red interna). Errores de validación y negocio con formato estándar de excepciones de Laravel.

| Método | Ruta | Descripción |
| --- | --- | --- |
| `POST` | `/api/v1/datamigrations/run` | Ejecuta una corrida síncrona; devuelve el informe completo (RF-06). |
| `GET` | `/api/v1/datamigrations` | Histórico de corridas, paginado. |
| `GET` | `/api/v1/datamigrations/{id}` | Detalle de la corrida: destinos y resultados por tabla. |
| `GET` | `/api/v1/datamigrations/{id}/targets/{key}` | Detalle de un destino dentro de la corrida. |
| `GET` | `/api/v1/datamigrations/health` | Conectividad y latencia del master y de cada destino. |

```php
// routes/api.php
Route::prefix('v1/datamigrations')->group(function () {
    Route::post('/run',    [MigrationController::class, 'run']);
    Route::get('/health',  [MigrationController::class, 'health']);
    Route::get('/',        [MigrationController::class, 'index']);
    Route::get('/{run}',            [MigrationController::class, 'show'])->whereNumber('run');
    Route::get('/{run}/targets/{key}', [MigrationController::class, 'showTarget'])->whereNumber('run');
});
```

### 7.1 `POST /run` — petición

```json
{
  "destinations": ["sucursal_oeste", "sucursal_este"],
  "tables": ["nom_pais", "nom_moneda", "nom_indicador"]
}
```

Ambos campos opcionales: omitidos ⇒ todos los destinos y tablas habilitadas en config. Validación (`RunMigrationRequest`): claves y nombres deben existir en la config → si no, `422`.

### 7.2 `POST /run` — respuesta `200` (informe síncrono)

```json
{
  "data": {
    "id": 42,
    "uuid": "8f14e45f-ea0f-4b64-a9b3-9f7d0c2a1e55",
    "status": "completed_with_errors",
    "started_at": "2026-12-06T10:00:00-04:00",
    "finished_at": "2026-12-06T10:02:13-04:00",
    "duration_ms": 133000,
    "totals": {
      "destinations": 2,
      "tables_ok": 237,
      "tables_failed": 1,
      "rows_read": 16076,
      "rows_inserted": 15234,
      "rows_updated": 842
    },
    "targets": [
      {
        "destination_key": "sucursal_oeste",
        "status": "completed",
        "tables_ok": 119,
        "tables_failed": 0,
        "rows_inserted": 15234,
        "rows_updated": 842,
        "duration_ms": 128000,
        "table_results": [
          {
            "table": "nom_pais",
            "status": "ok",
            "rows_read": 250,
            "rows_inserted": 3,
            "rows_updated": 247,
            "chunks_processed": 1,
            "duration_ms": 320,
            "events": []
          }
        ]
      },
      {
        "destination_key": "sucursal_este",
        "status": "failed",
        "error_message": "SQLSTATE[08006]: connection failed",
        "table_results": []
      }
    ]
  }
}
```

### 7.3 Otros códigos

- `422` destino o tabla no configurados:

```json
{
  "message": "El destino seleccionado no existe en la configuración.",
  "errors": { "destinations.0": ["Destino 'sucursal_norte' no configurado."] }
}
```

- `409` corrida concurrente sobre un destino (advisory lock no adquirido):

```json
{ "message": "Ya existe una corrida activa para el destino 'sucursal_oeste'." }
```

- `GET /health`:

```json
{
  "data": {
    "master": { "connection": "pgsql_master", "ok": true, "latency_ms": 12 },
    "destinations": {
      "sucursal_oeste": { "ok": true,  "latency_ms": 33 },
      "sucursal_este":  { "ok": false, "error": "SQLSTATE[08006]: connection failed" }
    }
  }
}
```

---

## 8. Plan de desarrollo guiado por TDD

**Ciclo por unidad de trabajo:** escribir el test que falla (red) → implementación mínima (green) → refactor bajo protección de tests. Los contratos se diseñan **desde el test** con fakes/spies (doble de pruebas que implementan la misma interfaz), garantizando LSP desde el primer día.

**Pirámide de pruebas:**

| Nivel | Qué cubre | Herramienta |
| --- | --- | --- |
| **Unitarias (~70 %)** | DTOs, `CatalogDependencyResolver`, `UpsertTableMigrator` con fakes, `MigrationOrchestrator` con fakes, `EloquentMigrationLogRepository` | Pest + fakes/spies |
| **Feature (~20 %)** | Endpoints HTTP (run, index, show, health), validaciones 422, 409 | Pest + `RefreshDatabase` |
| **Integración (~10 %)** | Upsert real `ON CONFLICT` (PK simple y compuesta), setval, disable/enable triggers, conectividad | Contenedor Docker `postgres:13` con un subesquema real del dump |

### 8.1 Catálogo de pruebas clave

| # | Componente | Prueba (Pest) |
| --- | --- | --- |
| 1 | LogRepository | `it('persiste el ciclo completo run → target → result')` |
| 2 | LogRepository | `it('acumula totales al cerrar target y run')` |
| 3 | DestinationRegistry | `it('ignora destinos disabled')` |
| 4 | DestinationRegistry | `it('registra conexiones dinamicas en runtime')` |
| 5 | DependencyResolver | `it('ordena topologicamente: nom_pais antes que nom_moneda')` |
| 6 | DependencyResolver | `it('detecta ciclos y lanza DependencyCycleException')` |
| 7 | DependencyResolver | `it('excluye del orden las FK hacia otros esquemas')` |
| 8 | UpsertTableMigrator | `it('aplica upsert por chunks y acumula estadisticas')` |
| 9 | UpsertTableMigrator | `it('propaga el fallo del writer y marca la tabla failed')` |
| 10 | Integración PG | `it('soporta conflict target compuesto (idmarca, idnaturaleza)')` |
| 11 | Integración PG | `it('realinea la secuencia al max(pk) tras el upsert')` |
| 12 | Integración PG | `it('deshabilita triggers durante la carga y los restaura')` |
| 13 | Orchestrator | `it('continua con otros destinos cuando uno falla')` |
| 14 | Orchestrator | `it('rechaza corridas concurrentes con advisory lock')` |
| 15 | Feature | `post /run devuelve 200 con informe completo`)` |
| 16 | Feature | `it('rechaza destinos inexistentes con 422')` / `GET detalle con 3 niveles` / `GET /health por conexion` |

### 8.2 Primer test (ejemplo red)

```php
<?php

use App\DataTransferObjects\Migration\ChunkStats;
use App\DataTransferObjects\Migration\DestinationConfig;
use App\DataTransferObjects\Migration\TableConfig;
use App\Repositories\Migration\Fakes\FakeSourceReader;
use App\Repositories\Migration\Fakes\FakeSequenceSynchronizer;
use App\Repositories\Migration\Fakes\SpyDestinationWriter;
use App\Services\Migration\UpsertTableMigrator;

it('aplica upsert por chunks y acumula estadisticas de la tabla', function () {
    $table      = TableConfig::fromArray('nom_pais', ['conflict_columns' => ['idpais']]);
    $destination = DestinationConfig::fromArray('sucursal_oeste', []);

    $reader = new FakeSourceReader([
        ['idpais' => 1, 'nombrepais' => 'Cuba',   'codigopais' => 'CUB'],
        ['idpais' => 2, 'nombrepais' => 'Mexico', 'codigopais' => 'MEX'],
    ]);

    $writer    = new SpyDestinationWriter(new ChunkStats(1, 1)); // 1 insert, 1 update
    $sequences = new FakeSequenceSynchronizer();

    $migrator = new UpsertTableMigrator($reader, $writer, $sequences, chunkSize: 500);

    $result = $migrator->migrate($table, $destination);

    expect($result->rowsRead)->toBe(2)
        ->and($result->rowsInserted)->toBe(1)
        ->and($result->rowsUpdated)->toBe(1)
        ->and($result->status)->toBe('ok')
        ->and($writer->calls)->toHaveCount(1)          // un solo chunk
        ->and($sequences->synced)->toContain('nom_pais');
});
```

### 8.3 Hitos de implementación (orden TDD)

| Hito | Entregable | Pruebas asociadas |
| --- | --- | --- |
| **M1** | Migraciones del log + modelos Eloquent + `EloquentMigrationLogRepository` | 1, 2 |
| **M2** | `ConfigDestinationRegistry` + registro dinámico de conexiones + `GET /health` | 3, 4, 16 (health) |
| **M3** | `CatalogDependencyResolver` (FKs desde `pg_constraint` del master) | 5, 6, 7 |
| **M4** | `PostgresSourceReader` + `PostgresDestinationWriter` + `UpsertTableMigrator` + `PostgresSequenceSynchronizer` | 8, 9, 10, 11, 12 |
| **M5** | `MigrationOrchestrator` + `MigrationController` + Resources + 409/422 | 13, 14, 15, 16 |

Cobertura objetivo del paquete `Migration`: **≥ 90 %** (RNF-02), medida con `pest --coverage`.

---

## 9. Estructura de carpetas del proyecto

```
migracion-datos-maestros/                         # Proyecto Laravel 13
├── app/
│   ├── Contracts/Migration/                      # 8 interfaces de dominio (§4.2)
│   ├── DataTransferObjects/Migration/             # TableConfig, DestinationConfig, TableResult...
│   ├── Models/                                    # MigrationRun, MigrationTarget, MigrationTableResult
│   ├── Repositories/Migration/
│   │   ├── PostgresSourceReader.php
│   │   ├── PostgresDestinationWriter.php
│   │   ├── PostgresSequenceSynchronizer.php
│   │   ├── EloquentMigrationLogRepository.php
│   │   ├── CatalogDependencyResolver.php
│   │   ├── ConfigDestinationRegistry.php
│   │   └── Fakes/                                 # dobles de prueba (mismos contratos)
│   ├── Services/Migration/
│   │   ├── UpsertTableMigrator.php
│   │   └── MigrationOrchestrator.php
│   ├── Http/
│   │   ├── Controllers/Api/V1/MigrationController.php
│   │   ├── Requests/RunMigrationRequest.php
│   │   └── Resources/                             # MigrationRunResource, MigrationTargetResource...
│   └── Providers/MigrationServiceProvider.php    # bindings contrato → implementación
├── config/data_migration.php                      # §6
├── database/migrations/                           # create_migration_log_tables
├── routes/api.php
└── tests/
    ├── Unit/Migration/
    ├── Feature/Migration/
    └── Integration/Migration/                     # postgres:13 (docker) + subesquema del dump
```

---

## 10. Riesgos y mitigaciones

| # | Riesgo | Prob. | Impacto | Mitigación |
| --- | --- | --- | --- | --- |
| 1 | Timeout HTTP síncrono con volúmenes altos | Media | Alto | Chunks + timeouts dimensionados (PHP-FPM / proxy); documentar límites; punto de extensión a Job asíncrono sin refactor (§4.7). |
| 2 | FKs cross-schema (31) hacia filas no presentes en destinos | Alta | Alto | Precondición de plataforma + validación post-carga reportada como warnings en `events` (RF-04, §2.4). |
| 3 | Triggers del destino alteran la carga (26 triggers, `chequear()`) | Media | Alto | `DISABLE TRIGGER ALL` transaccional por tabla y restauración garantizada (RF-08). |
| 4 | Upsert no elimina filas huérfanas del destino | Alta | Medio | Comportamiento aceptado por decisión del cliente; contadores origen/destino en el informe evidencian divergencias; `SnapshotTableMigrator` futuro como purge. |
| 5 | Tablas sin PK no migrables | Cierto | Medio | Excluidas por defecto y listadas en `excluded` (RF-12). |
| 6 | Ciclos de dependencia no resolvibles | Baja | Alto | `DependencyCycleException` con el ciclo listado + `depends_on` manual como override. |
| 7 | Corridas simultáneas sobre el mismo destino | Media | Medio | Advisory lock por destino; rechazo `409` (RF-11). |
| 8 | Desalineación de secuencias (112 `sec_*`) | Alta | Alto | `PostgresSequenceSynchronizer` con `setval` al `max(pk)` en cada tabla (RF-07). |
| 9 | Consumo de memoria con tablas grandes | Media | Medio | Generadores + keyset pagination: memoria O(chunk) (RNF-03). |

---

## 11. Criterios de aceptación y próximos pasos

### 11.1 Criterios de aceptación (verificables)

1. `POST /api/v1/datamigrations/run` migra todas las tablas habilitadas hacia todos los destinos habilitados y **responde síncronamente** con el informe completo (RF-01, RF-02, RF-06).
2. Añadir una base de datos destino **solo** requiere una entrada en `config/data_migration.php` (RF-01).
3. Añadir o excluir una tabla **solo** requiere una entrada de config (RF-01).
4. Cada tabla×destino genera un `migration_table_results` con `rows_read/inserted/updated`, chunks, duración, estado y error si aplica (RF-04).
5. Un fallo de destino o tabla no aborta la corrida y queda registrado con su estado (RF-05).
6. El orden de migración respeta las FKs internas del master — verificado por test (RF-03).
7. Tras cada corrida, las secuencias de los destinos quedan realineadas al máximo de su PK (RF-07).
8. Los triggers quedan deshabilitados durante la carga y restaurados al finalizar cada tabla (RF-08).
9. La suite Pest está en verde con cobertura ≥ 90 % del paquete `Migration` (RNF-02).
10. `GET /datamigrations`, `GET /datamigrations/{id}` y `GET /datamigrations/health` devuelven histórico, detalle 3 niveles y conectividad (RF-06).

### 11.2 Próximos pasos

1. **Confirmación de este diseño por el cliente** (punto de control acordado).
2. Implementación por hitos M1–M5 (§8.3) con TDD red–green–refactor.
3. Sembrado del listado completo de tablas con PK del master en `config/data_migration.php` (desde `pg_constraint`).
4. Entrega del repositorio con suite de pruebas, `docker-compose` de integración (postgres:13) y guía de despliegue.

> Diseño confirmado por el cliente. Implementación M1–M5 (TDD) entregada en `migracion-datos-maestros/`: 119 tablas reales sembradas en config, suite Pest (unit/feature/integración postgres:13) y guía de despliegue (README).
