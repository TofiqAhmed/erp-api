<?php

use App\Modules\Access\Http\Middleware\ApplyActiveCompanyScope;
use App\Modules\Access\Http\Middleware\LimitPageSize;
use App\Modules\Access\Http\Middleware\RejectDeactivatedUser;
use App\Modules\Access\Http\Middleware\SecureResponse;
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
    ->withCommands([
        __DIR__.'/../app/Modules/Access/Console/Commands',
        __DIR__.'/../app/Modules/Migration/Console/Commands',
        __DIR__.'/../app/Modules/TallySync/Console/Commands',
        __DIR__.'/../app/Modules/Sales/Console/Commands',
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->append(SecureResponse::class);
        $middleware->appendToGroup('api', [RejectDeactivatedUser::class, LimitPageSize::class]);
        $middleware->group('org-auth', [
            'auth:sanctum',
            ApplyActiveCompanyScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
