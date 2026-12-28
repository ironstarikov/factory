<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands()
    ->withMiddleware(function (Middleware $middleware): void {
        // Intake must persist the submission exactly as it was sent: Laravel's
        // global request sanitisers would otherwise trim the natural-language
        // request and null out empty strings, so the HTTP entry point would
        // store something different from the queue entry point.
        $isIntake = fn (Request $request) => $request->is('api/factory-requests');

        $middleware->trimStrings(except: [$isIntake]);
        $middleware->convertEmptyStringsToNull(except: [$isIntake]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
