<?php

use App\Exceptions\DuplicateEntry;
use App\Foundation\Application;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\EnsureRole;
use Illuminate\Database\UniqueConstraintViolationException;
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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();

        $middleware->alias([
            'role' => EnsureRole::class,
            'permission' => EnsurePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // MySQL's duplicate-key error repeats the duplicate value (e.g. a passport
        // number), so log it without the message and answer with a normal 422.
        $exceptions->report(fn (UniqueConstraintViolationException $e) => DuplicateEntry::report($e))->stop();
        $exceptions->render(fn (UniqueConstraintViolationException $e) => DuplicateEntry::render($e));
    })->create();
