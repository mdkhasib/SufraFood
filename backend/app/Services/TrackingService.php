<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\Location;
use App\Models\LocationPing;
use App\Models\User;
use App\Support\Features;

/**
 * On-duty movement tracking (branch staff, while checked in):
 *  - every branch has a zone: radius_m (everyone, default 100 m) and floor_radius_m (waiters / floor staff, default
 *    46 m = 150 ft), and away_minutes (default 15);
 *  - the app sends its position every few minutes while the person is checked in;
 *  - outside the zone for longer than away_minutes → their supervisor is told (the person's "reports to", and for
 *    branch staff also the branch manager; a branch manager's own boss when it is the manager who is away);
 *  - back inside → the same people are told.
 */
class TrackingService
{
    public static function on(): bool
    {
        return (bool) (int) Features::setting('tracking.enabled', 1);
    }

    public static function intervalMinutes(): int
    {
        return max(1, min(30, (int) Features::setting('tracking.interval_minutes', 2)));
    }

    /** waiters / floor staff: matched on role key or position (Company settings) */
    public static function isFloor(User $u): bool
    {
        $words = array_filter(array_map(fn ($w) => strtolower(trim($w)), explode(',', (string) Features::setting('tracking.floor_match', 'waiter,floor'))));
        $hay = strtolower(($u->role?->key ?? '').' '.($u->position ?? ''));
        foreach ($words as $w) {
            if (str_contains($hay, $w)) {
                return true;
            }
        }

        return false;
    }

    /** the branch this person works at today (their check-in location), when it has GPS */
    public static function zoneFor(User $u): ?Location
    {
        $att = Attendance::where('user_id', $u->id)->whereDate('date', today())->whereNotNull('check_in_at')->whereNull('check_out_at')->latest('id')->first();
        if (! $att) {
            return null;
        }
        $loc = Location::find($att->location_id ?: $u->location_id);

        return $loc && $loc->type === 'BRANCH' && $loc->lat && $loc->lng ? $loc : null;
    }

    /** should the app send positions now? */
    public static function shouldTrack(User $u): bool
    {
        return static::on() && ! $u->is_super_admin && $u->account_type === 'STAFF' && static::zoneFor($u) !== null;
    }

    public static function limitFor(User $u, Location $loc): int
    {
        return static::isFloor($u) ? (int) ($loc->floor_radius_m ?: 46) : (int) ($loc->radius_m ?: 100);
    }

    /** who hears about it: the person's boss; for branch staff also the branch manager (never the person themself) */
    public static function supervisors(User $u, Location $loc): array
    {
        $ids = [$u->manager_id];
        if ((int) $loc->manager_id !== $u->id) {
            $ids[] = $loc->manager_id;
        }

        return array_values(array_unique(array_filter($ids, fn ($id) => $id && $id !== $u->id)));
    }

    /** a position from the app. Returns what the app needs: keep tracking? how often? */
    public static function ping(User $u, float $lat, float $lng, ?float $accuracy = null): array
    {
        $loc = static::on() ? static::zoneFor($u) : null;
        if (! $loc) {
            if ($u->track_away_since) {
                $u->forceFill(['track_away_since' => null, 'track_alerted_at' => null])->save(); // checked out: nothing to watch
            }

            return ['tracking' => false];
        }
        $now = now();
        $dist = AttendanceService::distance((float) $loc->lat, (float) $loc->lng, $lat, $lng);
        $limit = static::limitFor($u, $loc);
        // a poor fix (accuracy worse than the zone) never counts as "away"
        $outside = $dist > $limit && ($accuracy === null || $accuracy <= max(60, $limit));
        // one stored point a minute is plenty for the trail
        if (! $u->track_last_at || $u->track_last_at->lt($now->copy()->subSeconds(50))) {
            LocationPing::create(['user_id' => $u->id, 'location_id' => $loc->id, 'lat' => $lat, 'lng' => $lng, 'accuracy' => $accuracy !== null ? (int) min(65000, $accuracy) : null,
                'distance_m' => $dist, 'outside' => $outside, 'created_at' => $now]);
        }
        $upd = ['track_last_at' => $now, 'track_last_m' => $dist];
        $alert = null;
        if ($outside) {
            $since = $u->track_away_since ?? $now;
            $upd['track_away_since'] = $since;
            $mins = (int) $since->diffInMinutes($now);
            if (! $u->track_alerted_at && $mins >= (int) ($loc->away_minutes ?: 15)) {
                $to = static::supervisors($u, $loc);
                Notifier::send($to, '📍 '.$u->name.' is away from '.$loc->name, ($u->position ?: $u->role?->name).' · '.$mins.' min outside · '.$dist.' m from the branch (zone '.$limit.' m)', 'warning', '/tracking?location='.$loc->id.'&user='.$u->id);
                $upd['track_alerted_at'] = $now;
                $alert = $to;
            }
        } elseif ($u->track_away_since) {
            if ($u->track_alerted_at) {
                Notifier::send(static::supervisors($u, $loc), '✅ '.$u->name.' is back at '.$loc->name, 'Away for '.(int) $u->track_away_since->diffInMinutes($now).' min', 'success', '/tracking?location='.$loc->id.'&user='.$u->id);
            }
            $upd += ['track_away_since' => null, 'track_alerted_at' => null];
        }
        $u->forceFill($upd)->save();

        return ['tracking' => true, 'interval' => static::intervalMinutes(), 'outside' => $outside, 'distance' => $dist, 'limit' => $limit, 'alerted' => $alert !== null];
    }

    /** the live board of one branch: everyone checked in, where they were last seen */
    public static function board(Location $loc): array
    {
        $ids = Attendance::whereDate('date', today())->where('location_id', $loc->id)->whereNotNull('check_in_at')->whereNull('check_out_at')->pluck('user_id');

        return User::with('role')->whereIn('id', $ids)->orderBy('name')->get()->map(function (User $u) use ($loc) {
            $last = LocationPing::where('user_id', $u->id)->whereDate('created_at', today())->latest('id')->first();
            $limit = static::limitFor($u, $loc);
            $awayMin = $u->track_away_since ? (int) $u->track_away_since->diffInMinutes(now()) : 0;

            return ['id' => $u->id, 'name' => $u->name, 'code' => $u->employee_code, 'position' => $u->position ?: $u->role?->name, 'floor' => static::isFloor($u), 'limit' => $limit,
                'lat' => $last ? (float) $last->lat : null, 'lng' => $last ? (float) $last->lng : null, 'distance' => $last?->distance_m,
                'seen' => $last?->created_at?->diffForHumans(), 'seen_min' => $last ? (int) $last->created_at->diffInMinutes(now()) : null,
                'away_min' => $awayMin, 'status' => ! $last ? 'NO_SIGNAL' : ($u->track_away_since ? ($u->track_alerted_at ? 'ALERTED' : 'AWAY') : 'INSIDE')];
        })->values()->all();
    }

    /** one person's trail today */
    public static function trail(User $u): array
    {
        return LocationPing::where('user_id', $u->id)->whereDate('created_at', today())->orderBy('id')->get(['lat', 'lng', 'distance_m', 'outside', 'created_at'])
            ->map(fn ($p) => ['lat' => (float) $p->lat, 'lng' => (float) $p->lng, 'd' => $p->distance_m, 'out' => (bool) $p->outside, 't' => $p->created_at->format('h:i A')])->all();
    }
}
