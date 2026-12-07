<?php

declare(strict_types=1);

use App\Exceptions\Migration\ConcurrencyException;
use App\Exceptions\Migration\DependencyCycleException;
use App\Exceptions\Migration\DestinationNotFoundException;
use App\Exceptions\Migration\TableNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // RF-11: corrida concurrente sobre el mismo destino → 409.
        $exceptions->render(function (ConcurrencyException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 409);
            }
        });

        // 422: destino/tabla no configurados o ciclo de dependencias (§7.3).
        $exceptions->render(function (DestinationNotFoundException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        });

        $exceptions->render(function (TableNotFoundException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        });

        $exceptions->render(function (DependencyCycleException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        });
    })
    ->create();
