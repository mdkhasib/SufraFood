<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\CommissionRule;
use App\Models\PosOrder;
use App\Models\StaffWalletEntry;
use App\Models\User;
use App\Support\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Commission members: owners (the 200+ people who put money into the company), partners, vendors, premium members.
 *  - A member is a person with a member type. Pure members (account type MEMBER) only see their wallet, withdrawals
 *    and referral sales; staff can have a member type too (e.g. the MD is also an owner) and keep their normal menus.
 *  - A POS bill (or a waiter's order) can carry a referral: the member's mobile number, typed or scanned from their
 *    QR card. When the bill is paid the member's commission (% of the food, all food or per menu category, by member
 *    type) goes to their wallet; they withdraw it like staff do.
 */
class MemberService
{
    public static function on(): bool
    {
        return (bool) (int) Features::setting('referral.enabled', 1);
    }

    /** key => name, from Company settings ("OWNER:Owner,PARTNER:Partner,…") */
    public static function types(): array
    {
        $out = [];
        foreach (explode(',', (string) Features::setting('members.types', 'OWNER:Owner,PARTNER:Partner,VENDOR:Vendor,PREMIUM:Premium member')) as $part) {
            [$k, $n] = array_pad(array_map('trim', explode(':', $part, 2)), 2, '');
            $k = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', $k));
            if ($k !== '') {
                $out[$k] = $n !== '' ? $n : ucfirst(strtolower($k));
            }
        }

        return $out ?: ['OWNER' => 'Owner'];
    }

    public static function typeName(?string $k): ?string
    {
        return $k ? (static::types()[$k] ?? ucfirst(strtolower($k))) : null;
    }

    /** the mobile number inside whatever was typed or scanned (+8801…, 8801…, 01…, a card QR "SUFRA-REF:01…" or a link with ?ref=) */
    public static function phoneFrom(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/[?&]ref=([+0-9]+)/', $raw, $m)) {
            $raw = $m[1];
        }
        $d = preg_replace('/\D/', '', $raw);
        if (str_starts_with($d, '880')) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 10 && str_starts_with($d, '1')) {
            $d = '0'.$d;
        }

        return strlen($d) >= 6 ? $d : null;
    }

    /** the member a referral number belongs to (active, with a member type) */
    public static function referrer(?string $raw): ?User
    {
        $phone = static::phoneFrom($raw);

        return $phone ? User::where('phone', $phone)->whereNotNull('member_type')->where('status', 'ACTIVE')->first() : null;
    }

    /** what the member's card QR holds: just the mobile number */
    public static function card(User $u): string
    {
        return $u->phone;
    }

    /** who is eating on a member's number */
    public const MODES = ['SELF' => 'Member himself / herself', 'GUEST' => 'Friend / family of the member'];

    public static function mode(?string $m): string
    {
        return strtoupper((string) $m) === 'SELF' ? 'SELF' : 'GUEST';
    }

    protected static array $rulesCache = [];

    /** the rule for a member type, menu category and mode: the category's own rule wins over "all food" */
    public static function rule(string $type, ?string $category, string $mode = 'GUEST'): ?CommissionRule
    {
        $rules = static::$rulesCache[$type] ??= CommissionRule::where('member_type', $type)->where('active', true)->get();
        $mode = static::mode($mode);
        $mine = $rules->where('applies_to', $mode);

        return ($category !== null ? $mine->firstWhere('category', $category) : null) ?? $mine->whereNull('category')->first();
    }

    public static function flush(): void
    {
        static::$rulesCache = [];
    }

    /** commission % for the member */
    public static function percentFor(string $type, ?string $category, string $mode = 'GUEST'): float
    {
        return min(static::maxCommission(), (float) (static::rule($type, $category, $mode)?->percent ?? 0));
    }

    /** Company settings caps: no rate can give more discount / pay more commission than these. */
    public static function maxDiscount(): float
    {
        return max(0, min(100, (float) Features::setting('members.max_discount_percent', 20)));
    }

    public static function maxCommission(): float
    {
        return max(0, min(100, (float) Features::setting('members.max_commission_percent', 15)));
    }

    /** discount % on the bill (the member eating, or their guests) */
    public static function discountFor(string $type, ?string $category, string $mode = 'GUEST'): float
    {
        return min(static::maxDiscount(), (float) (static::rule($type, $category, $mode)?->discount_percent ?? 0));
    }

    /** the member discount of a bill, line by line (category rates) */
    public static function memberDiscount(PosOrder $o): float
    {
        if (! static::on() || ! $o->referral_user_id) {
            return 0;
        }
        $type = User::whereKey($o->referral_user_id)->value('member_type');
        if (! $type) {
            return 0;
        }
        $sum = 0;
        foreach ($o->lines()->with('item')->get() as $l) {
            $pct = static::discountFor($type, $l->item?->category, $o->referral_mode ?? 'GUEST');
            $sum += (float) $l->total * $pct / 100;
        }

        return round($sum, 2);
    }

    /** all rates, for the POS screen to show the discount before saving */
    public static function ratesForPos(): array
    {
        return CommissionRule::where('active', true)->get(['member_type', 'category', 'applies_to', 'percent', 'discount_percent'])
            ->map(fn ($r) => ['type' => $r->member_type, 'cat' => $r->category, 'mode' => $r->applies_to, 'disc' => min(static::maxDiscount(), (float) $r->discount_percent), 'comm' => min(static::maxCommission(), (float) $r->percent)])->values()->all();
    }

    /** A bill was paid: commission to the referral member. Safe to call twice. */
    public static function payCommission(PosOrder $o): float
    {
        if (! static::on() || ! $o->referral_user_id || $o->commission_paid || $o->status !== 'PAID') {
            return 0;
        }
        $m = User::find($o->referral_user_id);
        if (! $m || ! $m->member_type) {
            return 0;
        }
        $o->loadMissing('lines.item');
        $factor = $o->subtotal > 0 ? max(0, ($o->subtotal - $o->discount) / $o->subtotal) : 0; // after all discounts (member's too), before VAT
        $total = 0;
        $why = [];
        foreach ($o->lines as $l) {
            $pct = static::percentFor($m->member_type, $l->item?->category, $o->referral_mode ?? 'GUEST');
            if ($pct <= 0) {
                continue;
            }
            $amt = round((float) $l->total * $factor * $pct / 100, 2);
            if ($amt > 0) {
                $total += $amt;
                $why[] = $l->item?->name.' '.rtrim(rtrim(number_format($pct, 2), '0'), '.').'%';
            }
        }
        $total = round($total, 2);
        DB::transaction(function () use ($o, $m, $total, $why) {
            if ($total > 0) {
                StaffWalletEntry::create(['user_id' => $m->id, 'amount' => $total, 'type' => 'COMMISSION', 'ref_type' => 'PosOrder', 'ref_id' => $o->id,
                    'location_id' => $o->location_id, 'note' => $o->number.' · '.($o->referral_mode === 'SELF' ? 'own meal' : 'guests').' · '.implode(', ', array_unique($why))]);
                LedgerService::post('Referral commission '.$o->number.' · '.$m->name, [['code' => '6610', 'debit' => $total, 'location_id' => $o->location_id], ['code' => '2400', 'credit' => $total, 'location_id' => $o->location_id, 'user_id' => $m->id]], $o, $o->location_id);
            }
            $o->update(['commission_paid' => true]);
        });
        if ($total > 0) {
            Notifier::send($m->id, '💰 Commission ৳'.number_format($total, 2), $o->number.' · '.$o->location?->name, 'success', '/wallet');
        }

        return $total;
    }

    public static function nextCode(): string
    {
        $last = User::where('employee_code', 'like', 'M-%')->orderByDesc('id')->value('employee_code');
        $n = $last ? (int) substr($last, 2) + 1 : 1;
        do {
            $code = 'M-'.str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (User::where('employee_code', $code)->exists());

        return $code;
    }

    public static function firstPassword(string $phone): string
    {
        return Features::setting('members.password', 'LAST6') === 'MOBILE' ? $phone : substr($phone, -6);
    }

    /** add one member, or give an existing person (staff or member, found by mobile) the member type */
    public static function upsert(array $d, User $by): array
    {
        $types = static::types();
        $type = strtoupper(trim((string) ($d['type'] ?? '')));
        if (! isset($types[$type])) {
            // "Owner" / "owner" / "Premium member" also work
            $type = array_search(strtolower(trim((string) ($d['type'] ?? ''))), array_map('strtolower', $types), true) ?: '';
        }
        if (! $type) {
            throw new BizException('Unknown member type "'.($d['type'] ?? '').'". Types: '.implode(', ', array_keys($types)).'.');
        }
        $phone = static::phoneFrom($d['mobile'] ?? null);
        $name = trim((string) ($d['name'] ?? ''));
        if (! $phone || strlen($phone) !== 11) {
            throw new BizException('A valid 11-digit mobile number is needed'.($name ? ' for '.$name : '').'.');
        }
        $email = trim((string) ($d['email'] ?? '')) ?: null;
        if ($email && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = null;
        }
        $u = User::where('phone', $phone)->first();
        if ($u) {
            $u->update(['member_type' => $type] + ($u->account_type === 'MEMBER' && $name ? ['name' => $name] : []) + ($email && ! $u->email && ! User::where('email', $email)->exists() ? ['email' => $email] : []));
            Audit::log('members.update', $u, null, ['type' => $type]);

            return [$u, false];
        }
        if ($name === '') {
            throw new BizException('Name missing for '.$phone.'.');
        }
        if ($email && User::where('email', $email)->exists()) {
            $email = null;
        }
        $u = User::create([
            'employee_code' => static::nextCode(), 'name' => $name, 'phone' => $phone, 'email' => $email,
            'password' => Hash::make(static::firstPassword($phone)), 'account_type' => 'MEMBER', 'member_type' => $type,
            'position' => $types[$type], 'status' => 'ACTIVE', 'language' => 'bn', 'employment_type' => 'MEMBER',
        ]);
        Audit::log('members.add', $u, null, ['type' => $type, 'by' => $by->employee_code]);

        return [$u, true];
    }

    /** rows from Excel / CSV: name, mobile (or phone), email, type — the form's type is used when a row has none */
    public static function import(array $rows, string $defaultType, User $by): array
    {
        $res = ['added' => 0, 'updated' => 0, 'errors' => []];
        foreach ($rows as $i => $r) {
            // a sheet with no heading row: first column the name, second the mobile
            if (isset($r[0]) || isset($r['_0'])) {
                $r = ['name' => $r[0] ?? $r['_0'] ?? '', 'mobile' => $r[1] ?? $r['_1'] ?? '', 'email' => $r[2] ?? $r['_2'] ?? '', 'type' => $r[3] ?? $r['_3'] ?? ''];
            }
            $d = ['name' => $r['name'] ?? $r['full name'] ?? $r['member name'] ?? '', 'mobile' => $r['mobile'] ?? $r['phone'] ?? $r['mobile number'] ?? $r['mobile no'] ?? $r['phone number'] ?? $r['phone no'] ?? $r['cell'] ?? $r['contact'] ?? $r['number'] ?? '',
                'email' => $r['email'] ?? $r['email address'] ?? '', 'type' => ($r['type'] ?? $r['member type'] ?? '') ?: $defaultType];
            if (trim($d['name'].$d['mobile']) === '') {
                continue;
            }
            try {
                [, $new] = static::upsert($d, $by);
                $res[$new ? 'added' : 'updated']++;
            } catch (BizException $e) {
                $res['errors'][] = 'Row '.($i + 2).': '.$e->getMessage();
            }
        }

        return $res;
    }

    /** referral sales and commission of one member */
    public static function sales(User $u, int $limit = 100)
    {
        $orders = PosOrder::with('location')->where('referral_user_id', $u->id)->whereIn('status', ['PAID', 'OPEN'])->latest('id')->limit($limit)->get();
        $comm = StaffWalletEntry::where('user_id', $u->id)->where('type', 'COMMISSION')->where('ref_type', 'PosOrder')->whereIn('ref_id', $orders->pluck('id'))->pluck('amount', 'ref_id');

        return $orders->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'branch' => $o->location?->name, 'date' => ($o->paid_at ?? $o->created_at)->format('d M Y h:i A'),
            'total' => (float) $o->total, 'status' => $o->status, 'commission' => (float) ($comm[$o->id] ?? 0), 'mode' => $o->referral_mode ?? 'GUEST', 'discount' => (float) $o->member_discount]);
    }

    public static function totals(User $u): array
    {
        $q = StaffWalletEntry::where('user_id', $u->id)->where('type', 'COMMISSION');

        return ['month' => round((float) (clone $q)->where('created_at', '>=', now()->startOfMonth())->sum('amount'), 2), 'all' => round((float) $q->sum('amount'), 2),
            'bills' => PosOrder::where('referral_user_id', $u->id)->where('status', 'PAID')->count()];
    }
}
