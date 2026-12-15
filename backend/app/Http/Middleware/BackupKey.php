<?php

namespace App\Http\Middleware;

use App\Services\SalesBackup;
use App\Support\DemoDb;
use Closure;
use Illuminate\Http\Request;

/** Only the main server holding the backup key gets through, and only while this installation is a backup server. */
class BackupKey
{
    public function handle(Request $request, Closure $next): mixed
    {
        DemoDb::use(false);
        if (! SalesBackup::keyFits($request->bearerToken())) {
            return response()->json(['message' => 'Missing or wrong backup key.'], 401);
        }
        if (SalesBackup::mode() !== 'BACKUP') {
            return response()->json(['message' => 'This server is not set as a backup server in its Company settings.'], 403);
        }

        return $next($request);
    }
}
