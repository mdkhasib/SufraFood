<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Location;
use App\Models\Roster;
use App\Models\ShiftSwap;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Shift swaps: an employee asks a colleague at the same branch to switch shifts on a day → the colleague agrees →
 * the branch manager approves → the two roster lines are exchanged (shift ↔ shift, or shift ↔ day off).
 */
class ShiftSwapService
{
    public static function managerFor(User $u): ?User
    {
        return User::find(Location::find($u->location_id)?->manager_id) ?? User::find($u->manager_id);
    }

    public static function canDecide(ShiftSwap $s, User $u): bool
    {
        if ($u->is_super_admin) {
            return true;
        }
        $loc = $s->requester?->location_id;

        return $u->id === $s->manager_id || ($u->hasPerm('shifts.manage') && ($u->isGroupWide() || $u->location_id === $loc));
    }

    public static function request(User $u, User $target, string $date, ?string $reason = null): ShiftSwap
    {
        if (! $u->hasPerm('shifts.swap')) {
            throw new BizException('Shift swaps are not enabled for you.');
        }
        $day = Carbon::parse($date)->startOfDay();
        if ($day->lt(today())) {
            throw new BizException('Choose today or a later day.');
        }
        if ($target->id === $u->id || $target->location_id !== $u->location_id || $target->status !== 'ACTIVE') {
            throw new BizException('Choose a colleague from your branch.');
        }
        $mine = Roster::with('shift')->where('user_id', $u->id)->whereDate('date', $day)->first();
        $theirs = Roster::with('shift')->where('user_id', $target->id)->whereDate('date', $day)->first();
        if (! $mine || ! $theirs) {
            throw new BizException('Both of you need a roster for '.$day->format('d M').'.');
        }
        if ($mine->is_off && $theirs->is_off) {
            throw new BizException('You are both off that day.');
        }
        if ((int) $mine->shift_template_id === (int) $theirs->shift_template_id && $mine->is_off === $theirs->is_off) {
            throw new BizException('You already have the same shift that day.');
        }
        if (ShiftSwap::whereIn('status', ['PENDING_TARGET', 'PENDING_MANAGER'])->whereDate('date', $day)
            ->where(fn ($q) => $q->whereIn('requester_id', [$u->id, $target->id])->orWhereIn('target_id', [$u->id, $target->id]))->exists()) {
            throw new BizException('There is already a swap waiting for that day.');
        }
        $s = ShiftSwap::create(['requester_id' => $u->id, 'target_id' => $target->id, 'date' => $day, 'manager_id' => static::managerFor($u)?->id, 'reason' => $reason, 'status' => 'PENDING_TARGET']);
        Notifier::send($target, '🔁 '.$u->name.' asks to switch shifts', $day->format('D d M').': you take '.static::label($mine).', '.$u->name.' takes '.static::label($theirs).($reason ? ' · '.$reason : ''), 'request', '/shift-swaps');

        return $s;
    }

    public static function label(?Roster $r): string
    {
        return ! $r ? '—' : ($r->is_off ? 'day off' : ($r->shift?->name.' '.substr((string) $r->shift?->start_time, 0, 5).'–'.substr((string) $r->shift?->end_time, 0, 5)));
    }

    /** The colleague agrees / says no. */
    public static function respond(ShiftSwap $s, User $u, bool $yes): ShiftSwap
    {
        if ($s->target_id !== $u->id || $s->status !== 'PENDING_TARGET') {
            throw new BizException('This swap is not waiting for you.');
        }
        $s->update(['status' => $yes ? 'PENDING_MANAGER' : 'REJECTED', 'decision_note' => $yes ? null : 'Colleague said no']);
        if ($yes) {
            Notifier::send(array_filter([$s->manager_id]), '🔁 Shift swap to approve', $s->requester->name.' ↔ '.$u->name.' on '.$s->date->format('D d M'), 'approval', '/shift-swaps');
        }
        Notifier::send($s->requester_id, $yes ? $u->name.' agreed to switch' : $u->name.' cannot switch', $s->date->format('D d M').($yes ? ' · waiting for the manager' : ''), $yes ? 'info' : 'warning', '/shift-swaps');

        return $s->fresh();
    }

    /** Branch manager approves → the roster lines are exchanged. */
    public static function decide(ShiftSwap $s, User $by, bool $approve, ?string $note = null): ShiftSwap
    {
        if (! static::canDecide($s, $by)) {
            throw new BizException('Only the branch manager can approve shift swaps.');
        }
        if ($s->status !== 'PENDING_MANAGER') {
            throw new BizException('This swap is not waiting for approval.');
        }
        DB::transaction(function () use ($s, $by, $approve, $note) {
            if ($approve) {
                $a = Roster::where('user_id', $s->requester_id)->whereDate('date', $s->date)->lockForUpdate()->first();
                $b = Roster::where('user_id', $s->target_id)->whereDate('date', $s->date)->lockForUpdate()->first();
                if (! $a || ! $b) {
                    throw new BizException('The roster changed — the swap cannot be done.');
                }
                $sa = [$a->shift_template_id, $a->is_off, $a->location_id];
                $a->update(['shift_template_id' => $b->shift_template_id, 'is_off' => $b->is_off, 'location_id' => $b->location_id ?? $a->location_id, 'no_show_notified' => false]);
                $b->update(['shift_template_id' => $sa[0], 'is_off' => $sa[1], 'location_id' => $sa[2] ?? $b->location_id, 'no_show_notified' => false]);
            }
            $s->update(['status' => $approve ? 'APPROVED' : 'REJECTED', 'decided_by' => $by->id, 'decided_at' => now(), 'decision_note' => $note]);
            Audit::log($approve ? 'shift.swap_approved' : 'shift.swap_rejected', $s);
        });
        Notifier::send([$s->requester_id, $s->target_id], $approve ? '✅ Shift swap approved' : 'Shift swap not approved', $s->date->format('D d M').' · '.$by->name.($note ? ' · '.$note : ''), $approve ? 'success' : 'warning', '/attendance/me');

        return $s->fresh();
    }

    public static function cancel(ShiftSwap $s, User $u): ShiftSwap
    {
        if ($s->requester_id !== $u->id || ! in_array($s->status, ['PENDING_TARGET', 'PENDING_MANAGER'])) {
            throw new BizException('You cannot cancel this.');
        }
        $s->update(['status' => 'CANCELLED']);

        return $s;
    }
}
