<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Attendance;
use App\Models\User;
use App\Support\AttendanceRules;
use Illuminate\Http\UploadedFile;

/**
 * Face attendance.
 *  1. Enrol: a front photo of the employee is taken in the app (by them or their manager); the phone measures the
 *     face (positions of eyes, brows, nose, mouth and face outline, aligned on the eyes) and sends those numbers.
 *  2. The branch manager checks the photo → VERIFIED.
 *  3. On the branch phone (cashier / manager) the employee looks at the camera and blinks; the phone measures the
 *     face again; the server finds who it is (or checks the person picked from the list) and checks them in / out.
 * The photo of every face check-in is kept, so the manager can look at it.
 */
class FaceService
{
    /** Clean the measurement vector the app sends. */
    public static function signature($raw): array
    {
        $v = is_string($raw) ? json_decode($raw, true) : $raw;
        if (! is_array($v) || count($v) < 20 || count($v) > 600) {
            throw new BizException('The face was not measured — hold the phone straight, good light, one face only.');
        }

        return array_map(fn ($x) => round((float) $x, 4), array_values($v));
    }

    /** 1 = identical face shape, 0 = completely different. */
    public static function score(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n < 20 || count($a) !== count($b)) {
            return 0;
        }
        $sum = 0;
        for ($i = 0; $i < $n; $i++) {
            $d = $a[$i] - $b[$i];
            $sum += $d * $d;
        }
        $rmse = sqrt($sum / $n);

        return round(max(0, 1 - $rmse / 0.3), 3);
    }

    public static function canEnrol(User $by, User $who): bool
    {
        return $by->id === $who->id || $by->is_super_admin
            || (($by->hasPerm('attendance.team_view') || AttendanceRules::isKiosk($by)) && ($by->isGroupWide() || $by->location_id === $who->location_id));
    }

    public static function enrol(User $by, User $who, UploadedFile $photo, $signature): User
    {
        if (! AttendanceRules::faceOn()) {
            throw new BizException('Face attendance is switched off.');
        }
        if (! static::canEnrol($by, $who)) {
            throw new BizException('You cannot take this person\'s face photo.');
        }
        $sig = static::signature($signature);
        $path = $photo->store('faces', 'public');
        // the manager's own enrolment of a team member counts as checked
        $verified = $by->id !== $who->id && ($by->hasPerm('attendance.team_view') || $by->is_super_admin);
        $who->update(['photo' => $path, 'face_signature' => $sig, 'face_status' => $verified ? 'VERIFIED' : 'PENDING',
            'face_verified_by' => $verified ? $by->id : null, 'face_verified_at' => $verified ? now() : null]);
        Audit::log('face.enrolled', $who, null, ['by' => $by->id, 'verified' => $verified]);
        if (! $verified) {
            $mgr = \App\Models\Location::find($who->location_id)?->manager_id ?? $who->manager_id;
            Notifier::send(array_filter([$mgr]), '🙂 Check face photo: '.$who->name, 'Approve it so '.$who->name.' can use face attendance', 'approval', '/attendance/faces');
        }

        return $who->fresh();
    }

    public static function verify(User $by, User $who, bool $ok): User
    {
        if (! $by->is_super_admin && ! ($by->hasPerm('attendance.team_view') && ($by->isGroupWide() || $by->location_id === $who->location_id))) {
            throw new BizException('Only the branch manager can check face photos.');
        }
        if (! $who->photo) {
            throw new BizException('No photo yet.');
        }
        $who->update(['face_status' => $ok ? 'VERIFIED' : 'REJECTED', 'face_verified_by' => $by->id, 'face_verified_at' => now()]);
        Notifier::send($who, $ok ? '✅ Face photo approved' : 'Face photo not accepted', $ok ? 'You can check in with your face on the branch phone.' : 'Please take a new, clear photo.', $ok ? 'success' : 'warning');

        return $who;
    }

    /** Staff at the branch phone's location whose face can be checked. */
    public static function candidates(User $kiosk)
    {
        return User::with('role')->where('status', 'ACTIVE')->where('face_status', 'VERIFIED')->whereNotNull('face_signature')
            ->when(! $kiosk->isGroupWide() || $kiosk->location_id, fn ($q) => $q->where('location_id', $kiosk->location_id))->get();
    }

    /**
     * The branch phone scanned a face: find the person (or check the picked one) and check them in, or out when
     * they are already in. Returns [attendance, user, action, score].
     */
    public static function punch(User $kiosk, $signature, ?int $userId, float $lat, float $lng, ?float $accuracy = null, ?UploadedFile $photo = null): array
    {
        if (! AttendanceRules::isKiosk($kiosk)) {
            throw new BizException('This phone is not set up for face attendance (Company settings → Attendance).');
        }
        $sig = static::signature($signature);
        $min = AttendanceRules::minScore();
        $people = static::candidates($kiosk);
        $scored = $people->map(fn ($u) => ['u' => $u, 's' => static::score($sig, (array) $u->face_signature)])->sortByDesc('s')->values();
        if ($userId) {
            $hit = $scored->first(fn ($x) => $x['u']->id === $userId);
            if (! $hit) {
                throw new BizException('This person has no approved face photo at this branch.');
            }
            if ($hit['s'] < $min) {
                throw new BizException('The face does not match '.$hit['u']->name.' (score '.number_format($hit['s'], 2).'). Try again facing the camera.');
            }
        } else {
            $hit = $scored->first();
            $second = $scored->get(1);
            if (! $hit || $hit['s'] < $min) {
                throw new BizException('Face not recognised — pick your name and try again.');
            }
            if ($second && $hit['s'] - $second['s'] < 0.04) {
                throw new BizException('Not sure who this is — pick your name and try again.');
            }
        }
        $who = $hit['u'];
        if (! AttendanceRules::faceAllowed($who)) {
            throw new BizException($who->name.' checks in with GPS on their own phone.');
        }
        $path = $photo?->store('attendance', 'public');
        $open = Attendance::where('user_id', $who->id)->whereDate('date', today())->first();
        if ($open && $open->check_in_at && ! $open->check_out_at) {
            $att = AttendanceService::faceCheckOut($kiosk, $who, $lat, $lng, $accuracy);
            $action = 'out';
        } elseif ($open) {
            throw new BizException($who->name.' already checked in and out today.');
        } else {
            $att = AttendanceService::faceCheckIn($kiosk, $who, $lat, $lng, $accuracy, $hit['s'], $path);
            $action = 'in';
        }

        return [$att, $who, $action, $hit['s']];
    }
}
