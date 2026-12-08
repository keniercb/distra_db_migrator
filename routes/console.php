<?php

declare(strict_types=1);

use App\Jobs\RunScheduledMigration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('about', function () {
    $this->comment('API de migración de datos maestros');
})->purpose('Información del proyecto');

/*
|--------------------------------------------------------------------------
| Job programado: migración diaria a las 00:00 (hora local configurada)
|--------------------------------------------------------------------------
| Los PARÁMETROS de la corrida (destinos, tablas) se especifican DENTRO del
| job: App\Jobs\RunScheduledMigration (constantes DEFAULT_*).
|
| - withoutOverlapping / onOneServer: no apilan corridas si una tarda más de
|   24 h o si hay varios nodos → requieren CACHE_STORE con locks (database,
|   redis, memcached; file NO soporta locks).
| - La protección a nivel de datos (RF-11) es independiente: el advisory lock
|   por destino del orquestador hace que una corrida manual simultánea sobre
|   un mismo destino reciba ConcurrencyException (409), sin corromper datos.
| - Desactivar el horario: DM_SCHEDULE_ENABLED=false en .env.
|
| Despliegue: cron por minuto `php artisan schedule:run` (ver README §8) o
| `php artisan schedule:work` en desarrollo.
*/
Schedule::job(new RunScheduledMigration())
    ->dailyAt(config('data_migration.schedule.time', '00:00'))
    ->timezone(config('data_migration.schedule.timezone', 'America/Caracas'))
    ->withoutOverlapping()
    ->onOneServer()
    ->when(fn (): bool => (bool) config('data_migration.schedule.enabled', true));
