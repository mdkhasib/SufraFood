<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A token made for the website portal opens only what the portal shows — never billing, stock or approvals —
 * and nothing at all until a weak first password has been changed. Phone-app tokens are untouched.
 */
class PortalToken
{
    public const NAME = 'portal';

    /** method + path (under /api) a portal token may call, besides /portal/* */
    private const ALSO = ['POST logout', 'GET payslips', 'GET leave', 'POST leave', 'GET attendance/month', 'GET notifications', 'GET member', 'GET my-wallet', 'GET dashboard'];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $token = $user?->currentAccessToken();
        $path = preg_replace('#^api/#', '', $request->path());
        $portalPath = str_starts_with($path, 'portal/');

        if (! $token instanceof PersonalAccessToken || $token->name !== self::NAME) {
            return $portalPath ? response()->json(['message' => 'Sign in through the website portal.'], 401) : $next($request);
        }
        if ($user->status !== 'ACTIVE') {
            $token->delete();

            return response()->json(['message' => 'Your account is not active.'], 401);
        }
        $call = ($request->isMethod('HEAD') ? 'GET' : $request->method()).' '.$path;
        if (! $portalPath && ! in_array($call, self::ALSO, true)) {
            return response()->json(['message' => 'The portal cannot do this. Use the ERP or the app.'], 403);
        }
        if ($user->must_change_password && ! in_array($path, ['portal/password', 'logout'], true)) {
            return response()->json(['message' => 'Change your password first.'], 403);
        }

        return $next($request);
    }
}
