<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;

Artisan::command('about', function () {
    $this->comment('API de migración de datos maestros');
})->purpose('Información del proyecto');
