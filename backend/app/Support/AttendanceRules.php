<?php

namespace App\Support;

use App\Models\User;

/** Company settings → Attendance: how each role checks in (GPS on own phone, face on the branch phone, or both). */
class AttendanceRules
{
    /** [role_key => GPS|FACE|BOTH] — roles not listed may use both. */
    public static function methods(): array
    {
        $m = json_decode((string) Features::setting('attendance.methods', '{}'), true);

        return is_array($m) ? $m : [];
    }

    public static function method(User $u): string
    {
        if (! static::faceOn()) {
            return 'GPS';
        }

        return static::methods()[$u->role?->key] ?? 'BOTH';
    }

    public static function gpsAllowed(User $u): bool
    {
        return static::method($u) !== 'FACE';
    }

    public static function faceAllowed(User $u): bool
    {
        return static::faceOn() && static::method($u) !== 'GPS';
    }

    public static function faceOn(): bool
    {
        return (bool) (int) Features::setting('attendance.face_enabled', 1);
    }

    /** Whose phone can scan faces for everyone (the branch phone): cashier, branch manager … (role keys). */
    public static function isKiosk(User $u): bool
    {
        if (! static::faceOn()) {
            return false;
        }
        if ($u->is_super_admin) {
            return true;
        }
        $roles = array_filter(array_map('trim', explode(',', (string) Features::setting('attendance.face_kiosk_roles', 'cashier,branch_manager'))));

        return in_array($u->role?->key, $roles, true);
    }

    public static function minScore(): float
    {
        return min(0.95, max(0.5, (float) Features::setting('attendance.face_min_score', 0.8)));
    }
}
