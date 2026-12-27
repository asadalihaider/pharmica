<?php

use App\Http\Middleware\DeviceContext;
use App\Http\Middleware\TenantWebContext;
use App\Http\Middleware\WebContext;
use App\Modules\Monitoring\DatabaseErrors;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Log;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant.web' => TenantWebContext::class,
            'web.context' => WebContext::class,
            'tenant.device' => DeviceContext::class,
        ]);

        // The tenant transaction opens after the session starts and before any
        // authentication middleware loads the user (TEN-2).
        $middleware->appendToPriorityList(StartSession::class, TenantWebContext::class);
        $middleware->appendToPriorityList(StartSession::class, WebContext::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A database error's message holds the row's values: log it without them (SAF-5).
        $exceptions->report(function (Throwable $e): bool {
            $cause = DatabaseErrors::in($e);
            if ($cause === null) {
                return true;
            }
            if (DatabaseErrors::isReadOnly($e)) {
                return false;
            }
            Log::error('Database error', DatabaseErrors::context($cause));

            return false;
        });

        // The back office shows its own message for this status (AdminPanelProvider).
        $exceptions->render(fn (Throwable $e) => DatabaseErrors::isReadOnly($e)
            ? response('Your access is read-only. Nothing was saved.', 423)
            : null);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
