<?php

use App\Exceptions\BizException;
use App\Http\Middleware\BackupKey;
use App\Http\Middleware\PortalToken;
use App\Http\Middleware\RequireCompanyAdmin;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\RequireSuperAdmin;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SiteKey;
use App\Http\Middleware\UseDemoDb;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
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
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'perm' => RequirePermission::class,
            'backup.key' => BackupKey::class,
            'site' => SiteKey::class, 'portal.token' => PortalToken::class, 'super' => RequireSuperAdmin::class,
            'admin' => RequireCompanyAdmin::class,
        ]);
        // demo mode: choose the production or the demo database before the user is looked up (and before route bindings)
        $middleware->web(append: [UseDemoDb::class, SetLocale::class]);
        $middleware->api(prepend: [UseDemoDb::class]);
        $middleware->api(append: [SetLocale::class]);
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: UseDemoDb::class);
        $middleware->redirectGuestsTo('/login');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(function (BizException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->with('error', $e->getMessage());
        });
    })->create();
