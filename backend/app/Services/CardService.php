<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\IdCard;
use App\Models\User;
use App\Models\UserProfile;
use App\Support\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CardService
{
    /** why this person cannot get this card, or null */
    public static function refusal(User $u, string $type): ?string
    {
        if (! isset(IdCard::TYPES[$type])) {
            return 'Unknown card type.';
        }
        if ($u->status !== 'ACTIVE') {
            return 'This person is not active.';
        }
        if ($type === 'MEMBER') {
            return $u->member_type ? null : 'This person is not a member.';
        }
        if ($u->isMember()) {
            return 'Members get a member card, not a staff card.';
        }
        // shareholders do not give staff instructions, so their card must not look like staff authority.
        // Someone who is both (the MD) is a member of a department and gets both cards.
        if ($type === 'STAFF_ID' && $u->role?->key === 'owner' && ! $u->department_id) {
            return 'An owner does not get a staff ID card. Give them a department first if they also work here.';
        }

        return null;
    }

    /** a new card; an earlier one of the same type stops working */
    public static function issue(User $u, string $type, ?User $by = null): IdCard
    {
        if ($why = static::refusal($u, $type)) {
            throw new BizException($why);
        }

        return DB::transaction(function () use ($u, $type, $by) {
            UserProfile::of($u);
            IdCard::where('user_id', $u->id)->where('type', $type)->where('status', 'ACTIVE')->get()
                ->each(fn (IdCard $old) => static::cancel($old, 'Replaced by a new card', $by));
            $months = max(1, (int) Features::setting('cards.valid_months', 12));
            $card = IdCard::create(['user_id' => $u->id, 'type' => $type, 'number' => $u->employee_code, 'code' => Str::random(24),
                'issued_at' => today(), 'valid_until' => today()->addMonthsNoOverflow($months), 'status' => 'ACTIVE', 'issued_by' => $by?->id]);
            Audit::log('card.issue', $card, null, ['type' => $type, 'for' => $u->employee_code]);

            return $card;
        });
    }

    public static function cancel(IdCard $card, string $reason, ?User $by = null): void
    {
        if ($card->status !== 'ACTIVE') {
            return;
        }
        $card->update(['status' => 'CANCELLED', 'cancelled_at' => now(), 'cancelled_by' => $by?->id, 'cancel_reason' => Str::limit($reason, 250, '')]);
        Audit::log('card.cancel', $card, null, ['reason' => $reason]);
    }
}
