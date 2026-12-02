<?php

namespace App\Http\Middleware;

use App\Support\DemoDb;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Picks the database for this request before anyone is signed in:
 *  - app: a token "demo~…" belongs to the demo database;
 *  - web: the session says db = demo (the session itself always lives in production).
 * Demo work is refused when demo mode is off, except for the Super Admin's own "switch" into a demo account.
 */
class UseDemoDb
{
    public function handle(Request $request, Closure $next)
    {
        DemoDb::use(false);
        $bearer = (string) $request->bearerToken();
        if (str_starts_with($bearer, DemoDb::TOKEN_PREFIX)) {
            $plain = substr($bearer, strlen(DemoDb::TOKEN_PREFIX));
            if (! DemoDb::ready()) {
                return response()->json(['message' => 'The demo database is not available. Sign in again.'], 401);
            }
            DemoDb::use(true);
            if (! DemoDb::modeOn() && ! str_starts_with((string) PersonalAccessToken::findToken($plain)?->name, \App\Services\AccountSwitch::TOKEN_PREFIX)) {
                DemoDb::use(false);

                return response()->json(['message' => 'Demo mode is off. Sign in again.'], 401);
            }
            $request->headers->set('Authorization', 'Bearer '.$plain);
        } elseif ($request->hasSession() && $request->session()->get('db') === 'demo') {
            $switched = (bool) $request->session()->get('switched_from');
            if (! DemoDb::ready() || (! $switched && ! DemoDb::modeOn())) {
                $request->session()->forget(['db', 'switched_from']);
                auth()->guard('web')->logout();
                $request->session()->invalidate();

                return $request->expectsJson() ? response()->json(['message' => 'Demo mode is off.'], 401) : redirect('/login')->with('error', 'Demo mode was switched off. Sign in again.');
            }
            DemoDb::use(true);
        }

        return $next($request);
    }
}
