<?php

use App\Exceptions\BizException;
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
            'perm' => \App\Http\Middleware\RequirePermission::class,
            'site' => \App\Http\Middleware\SiteKey::class, 'portal.token' => \App\Http\Middleware\PortalToken::class, 'super' => \App\Http\Middleware\RequireSuperAdmin::class,
            'admin' => \App\Http\Middleware\RequireCompanyAdmin::class,
        ]);
        // demo mode: choose the production or the demo database before the user is looked up (and before route bindings)
        $middleware->web(append: [\App\Http\Middleware\UseDemoDb::class, \App\Http\Middleware\SetLocale::class]);
        $middleware->api(prepend: [\App\Http\Middleware\UseDemoDb::class]);
        $middleware->api(append: [\App\Http\Middleware\SetLocale::class]);
        $middleware->prependToPriorityList(before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class, prepend: \App\Http\Middleware\UseDemoDb::class);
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
