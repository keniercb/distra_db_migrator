<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Run The Application
|--------------------------------------------------------------------------
|
| Laravel 13 (esqueleto): punto de entrada HTTP.
|
*/

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Registra el autoloader de Composer.
require __DIR__.'/../vendor/autoload.php';

// Arranca la aplicación.
$app = require __DIR__.'/../bootstrap/app.php';

// Atiende la petición y envía la respuesta.
$app->handleRequest(Request::capture());
