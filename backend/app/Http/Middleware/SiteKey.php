<?php

namespace App\Http\Middleware;

use App\Models\SiteClient;
use App\Support\DemoDb;
use Closure;
use Illuminate\Http\Request;

/** Only a website holding its own secret key gets through. Websites always see the production data. */
class SiteKey
{
    public function handle(Request $request, Closure $next, ?string $need = null)
    {
        DemoDb::use(false);
        $client = SiteClient::findByKey($request->header('X-Site-Key'));
        if (! $client) {
            return response()->json(['message' => 'Missing or wrong site key.'], 401);
        }
        if ($need === 'portal' && ! $client->portal) {
            return response()->json(['message' => 'This website may not sign people in.'], 403);
        }
        if (! $client->last_used_at || $client->last_used_at->lt(now()->subMinutes(5))) {
            $client->forceFill(['last_used_at' => now()])->saveQuietly();
        }
        $request->attributes->set('site_client', $client);

        return $next($request);
    }
}
