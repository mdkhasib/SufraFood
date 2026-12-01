<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Attendance;
use App\Models\MoneyAccount;
use App\Models\PosOrder;
use App\Models\ProfitShareRule;
use App\Models\StaffWalletEntry;
use App\Models\User;
use App\Models\WalletWithdrawal;
use App\Support\Features;
use Illuminate\Support\Facades\DB;

/**
 * Profit share on pushed products and every employee's wallet.
 *  - A rule says: for each portion of <menu item> sold at <branch / every branch>, ৳X to the waiter who took the
 *    order and ৳Y to each person of <role> who checked in at that branch that day (or split among them).
 *  - Paid bills credit the wallets; staff ask to withdraw to their bKash / Nagad / bank; accounts pays it out.
 */
class WalletService
{
    public static function on(): bool
    {
        return (bool) (int) Features::setting('profit_share.enabled', 1);
    }

    public static function balance(User|int $u): float
    {
        return round((float) StaffWalletEntry::where('user_id', $u instanceof User ? $u->id : $u)->sum('amount'), 2);
    }

    /** Money already asked for and not paid out yet. */
    public static function pending(User|int $u): float
    {
        return round((float) WalletWithdrawal::where('user_id', $u instanceof User ? $u->id : $u)->where('status', 'PENDING')->sum('amount'), 2);
    }

    public static function methods(): array
    {
        $all = ['BKASH' => 'bKash', 'NAGAD' => 'Nagad', 'BANK' => 'Bank account', 'CASH' => 'Cash from accounts'];
        $on = array_filter(array_map('trim', explode(',', strtoupper((string) Features::setting('wallet.methods', 'BKASH,NAGAD,BANK,CASH')))));

        return array_intersect_key($all, array_flip($on ?: array_keys($all)));
    }

    /** The rule for an item at a branch: the branch's own rule wins over the "every branch" one. */
    public static function ruleFor(int $itemId, int $locationId): ?ProfitShareRule
    {
        return ProfitShareRule::where('item_id', $itemId)->where('active', true)
            ->where(fn ($q) => $q->whereNull('location_id')->orWhere('location_id', $locationId))
            ->orderByRaw('location_id is null')->first();
    }

    /** A bill was paid: share the profit of pushed products. Safe to call twice. */
    public static function shareOrder(PosOrder $o): float
    {
        if (! static::on() || $o->shares_paid || $o->status !== 'PAID') {
            return 0;
        }
        $o->loadMissing('lines.item', 'table');
        $credits = []; // user_id => [amount, notes[]]
        $add = function (int $uid, float $amt, string $why) use (&$credits) {
            if ($amt <= 0) {
                return;
            }
            $credits[$uid] ??= [0, []];
            $credits[$uid][0] += $amt;
            $credits[$uid][1][] = $why;
        };
        $day = ($o->paid_at ?? now())->toDateString();
        $split = Features::setting('profit_share.role_split', 'EACH') === 'SPLIT';
        foreach ($o->lines as $l) {
            $rule = static::ruleFor($l->item_id, $o->location_id);
            if (! $rule) {
                continue;
            }
            $qty = (float) $l->qty;
            $name = $l->item?->name;
            // the waiter who took the order (waiter app); a QR table order → the table's waiters share it
            if ($rule->waiter_amount > 0) {
                $takers = $o->waiter_id ? [$o->waiter_id] : ($o->table ? $o->table->waiters()->where('status', 'ACTIVE')->pluck('users.id')->all() : []);
                foreach ($takers as $uid) {
                    $add($uid, round($rule->waiter_amount * $qty / count($takers), 2), $name.' ×'.$qty.' (order)');
                }
            }
            foreach ((array) $rule->role_amounts as $role => $amt) {
                if ((float) $amt <= 0) {
                    continue;
                }
                $people = Attendance::whereDate('date', $day)->where('location_id', $o->location_id)
                    ->whereHas('user', fn ($q) => $q->where('status', 'ACTIVE')->whereHas('role', fn ($r) => $r->where('key', $role)))->pluck('user_id')->unique()->values()->all();
                foreach ($people as $uid) {
                    $add($uid, round((float) $amt * $qty / ($split ? count($people) : 1), 2), $name.' ×'.$qty.' ('.str_replace('_', ' ', $role).')');
                }
            }
        }
        $total = 0;
        DB::transaction(function () use ($o, $credits, &$total) {
            foreach ($credits as $uid => [$amt, $why]) {
                StaffWalletEntry::create(['user_id' => $uid, 'amount' => round($amt, 2), 'type' => 'SHARE', 'ref_type' => 'PosOrder', 'ref_id' => $o->id,
                    'location_id' => $o->location_id, 'note' => $o->number.' · '.implode(', ', array_unique($why))]);
                $total += round($amt, 2);
            }
            if ($total > 0) {
                LedgerService::post('Profit share '.$o->number, [['code' => '6600', 'debit' => $total, 'location_id' => $o->location_id], ['code' => '2400', 'credit' => $total, 'location_id' => $o->location_id]], $o, $o->location_id);
            }
            $o->update(['shares_paid' => true]);
        });

        return $total;
    }

    /** Ask accounts to pay out. */
    public static function requestWithdrawal(User $u, float $amount, string $method, ?string $accountNo = null, ?string $note = null): WalletWithdrawal
    {
        $amount = round($amount, 2);
        $min = (float) Features::setting('wallet.min_withdraw', 200);
        if (! isset(static::methods()[$method])) {
            throw new BizException('Choose how you want to be paid.');
        }
        if ($amount < $min) {
            throw new BizException('The minimum withdrawal is ৳'.number_format($min).'.');
        }
        $free = static::balance($u) - static::pending($u);
        if ($amount > $free + 0.001) {
            throw new BizException('You can withdraw up to ৳'.number_format(max(0, $free), 2).'.');
        }
        $accountNo = $accountNo ?: match ($method) { 'BKASH' => $u->payout_bkash, 'NAGAD' => $u->payout_nagad, 'BANK' => $u->payout_bank, default => null };
        if ($method !== 'CASH' && ! $accountNo) {
            throw new BizException('Add your '.static::methods()[$method].' number in your profile first.');
        }
        $w = WalletWithdrawal::create(['number' => Numbering::next('WD', 'wallet_withdrawals'), 'user_id' => $u->id, 'amount' => $amount, 'method' => $method, 'account_no' => $accountNo, 'note' => $note]);
        Notifier::send(Notifier::usersWithPerm('acc.manage'), '💰 Withdrawal request '.$w->number, $u->name.' · ৳'.number_format($amount).' to '.static::methods()[$method].($accountNo ? ' '.$accountNo : ''), 'request', '/wallet/withdrawals');

        return $w;
    }

    /** Accounts sends the money and records it. */
    public static function pay(WalletWithdrawal $w, User $by, int $moneyAccountId, ?string $reference = null): WalletWithdrawal
    {
        if (! $by->hasPerm('acc.manage')) {
            throw new BizException('Only accounts can pay withdrawals.');
        }
        if ($w->status !== 'PENDING') {
            throw new BizException('This withdrawal is already '.strtolower($w->status).'.');
        }
        if (static::balance($w->user_id) + 0.001 < $w->amount) {
            throw new BizException('The wallet has only ৳'.number_format(static::balance($w->user_id), 2).'.');
        }
        $ma = MoneyAccount::findOrFail($moneyAccountId);
        LedgerService::ensureFunds($ma, (float) $w->amount);
        DB::transaction(function () use ($w, $by, $ma, $reference) {
            StaffWalletEntry::create(['user_id' => $w->user_id, 'amount' => -$w->amount, 'type' => 'WITHDRAWAL', 'ref_type' => 'WalletWithdrawal', 'ref_id' => $w->id, 'note' => $w->number.' · '.$w->method.($reference ? ' · '.$reference : '')]);
            LedgerService::post('Wallet withdrawal '.$w->number.' · '.$w->user->name, [['code' => '2400', 'debit' => $w->amount, 'user_id' => $w->user_id], LedgerService::moneyLine($ma, 0, (float) $w->amount, $w->number)], $w);
            $w->update(['status' => 'PAID', 'decided_by' => $by->id, 'decided_at' => now(), 'money_account_id' => $ma->id, 'reference' => $reference]);
        });
        Notifier::send($w->user_id, '✅ ৳'.number_format($w->amount).' sent', static::methods()[$w->method].($w->account_no ? ' '.$w->account_no : '').($reference ? ' · ref '.$reference : ''), 'success', '/wallet');

        return $w->fresh();
    }

    public static function reject(WalletWithdrawal $w, User $by, string $reason): WalletWithdrawal
    {
        if (! $by->hasPerm('acc.manage') && $by->id !== $w->user_id) {
            throw new BizException('Not allowed.');
        }
        if ($w->status !== 'PENDING') {
            throw new BizException('This withdrawal is already '.strtolower($w->status).'.');
        }
        $mine = $by->id === $w->user_id;
        $w->update(['status' => $mine ? 'CANCELLED' : 'REJECTED', 'decided_by' => $by->id, 'decided_at' => now(), 'note' => trim(($w->note ? $w->note.' · ' : '').$reason)]);
        if (! $mine) {
            Notifier::send($w->user_id, 'Withdrawal '.$w->number.' not paid', $reason, 'warning', '/wallet');
        }

        return $w;
    }
}
