<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Location;
use App\Models\SiteClient;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\DemoDb;
use Illuminate\Support\Facades\Http;

/**
 * Tells the websites "this changed" so their pages update at once. A POST to each website's refresh address,
 * signed with that website's refresh secret: X-ERP-Signature = HMAC-SHA256 of the body.
 */
class SiteRefresh
{
    public static function watch(): void
    {
        foreach ([Brand::class => 'brands', Location::class => 'branches', UserProfile::class => 'people'] as $model => $what) {
            $model::saved(fn () => static::changed($what));
            $model::deleted(fn () => static::changed($what));
        }
        User::updated(function (User $u) {
            if ($u->wasChanged(['name', 'name_bn', 'position', 'status'])) {
                static::changed('people');
            }
        });
    }

    /** sent once per request, after the answer has gone out */
    public static function changed(string $what): void
    {
        if (DemoDb::active()) {
            return;
        }
        defer(fn () => static::send($what), 'site-refresh-'.$what);
    }

    public static function send(string $what): void
    {
        try {
            $clients = SiteClient::where('active', true)->whereNotNull('refresh_url')->get();
        } catch (\Throwable) {
            return; // the table is not there yet (fresh install)
        }
        foreach ($clients as $c) {
            try {
                $body = json_encode(['changed' => $what, 'at' => now()->toIso8601String()]);
                Http::timeout(5)->withHeaders(['X-ERP-Signature' => hash_hmac('sha256', $body, (string) $c->refreshSecret())])
                    ->withBody($body, 'application/json')->post($c->refresh_url);
            } catch (\Throwable $e) {
                report($e); // the website also refreshes on its own clock
            }
        }
    }
}
