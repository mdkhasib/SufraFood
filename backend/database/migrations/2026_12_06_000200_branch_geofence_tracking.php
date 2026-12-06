<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Branch geofence + on-duty movement tracking: while someone is checked in, the app sends its position every few
 * minutes; when they stay outside their branch's zone longer than allowed their supervisor is told.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $t) {
            $t->unsignedInteger('floor_radius_m')->default(46)->after('radius_m'); // waiters / floor staff: 150 ft
            $t->unsignedInteger('away_minutes')->default(15)->after('floor_radius_m');
        });
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('track_last_at')->nullable();
            $t->unsignedInteger('track_last_m')->nullable();
            $t->timestamp('track_away_since')->nullable();
            $t->timestamp('track_alerted_at')->nullable();
        });
        Schema::create('location_pings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $t->decimal('lat', 10, 7);
            $t->decimal('lng', 10, 7);
            $t->unsignedSmallInteger('accuracy')->nullable();
            $t->unsignedInteger('distance_m')->nullable();
            $t->boolean('outside')->default(false);
            $t->timestamp('created_at')->nullable();
            $t->index(['user_id', 'created_at']);
            $t->index(['location_id', 'created_at']);
        });
        // every branch: a 100 m zone (unless it was set wider)
        DB::table('locations')->where('type', 'BRANCH')->where('radius_m', '<', 100)->update(['radius_m' => 100]);
    }

    public function down(): void
    {
        Schema::dropIfExists('location_pings');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['track_last_at', 'track_last_m', 'track_away_since', 'track_alerted_at']));
        Schema::table('locations', fn (Blueprint $t) => $t->dropColumn(['floor_radius_m', 'away_minutes']));
    }
};
