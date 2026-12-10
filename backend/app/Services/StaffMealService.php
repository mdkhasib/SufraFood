<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Item;
use App\Models\PosOrder;
use App\Models\StaffMealShare;
use App\Models\User;
use App\Support\Features;
use Illuminate\Support\Facades\DB;

/**
 * Staff meals. Everyone has a daily food allowance (company default, or their role's own figure) that starts again
 * every day — nothing is carried forward and it is not money in the wallet. The cashier puts the meal on the POS:
 * the kitchen gets a ticket and the stock is used by recipe, but it is NOT a sale (status STAFF, no payment, no VAT);
 * its food cost goes to the "Staff Meals" expense. Several people can share one meal: the value is split equally
 * and each part comes out of that person's own allowance.
 */
class StaffMealService
{
    public static function on(): bool
    {
        return (bool) (int) Features::setting('pos.staff_meal', 1) && Features::enabled('pos.core', null, true);
    }

    public static function companyDefault(): float
    {
        return max(0, (float) Features::setting('pos.staff_meal_daily', 220));
    }

    public static function allowance(User $u): float
    {
        if (! static::on() || $u->account_type === 'MEMBER' || $u->status !== 'ACTIVE') {
            return 0;
        }
        $own = $u->role?->meal_allowance;

        return $own === null ? static::companyDefault() : max(0, (float) $own);
    }

    /** one person's shares of the meals that still count, on one day */
    private static function shares($userIds, $date = null)
    {
        return StaffMealShare::whereIn('user_id', (array) $userIds)
            ->whereHas('order', fn ($q) => $q->where('status', 'STAFF')->whereDate('created_at', $date ?? today()));
    }

    /** value this person has eaten on one day */
    public static function used(int $userId, $date = null): float
    {
        return round((float) static::shares($userId, $date)->sum('amount'), 2);
    }

    /** What the staff member sees: allowance, eaten, left and the meals of the day. */
    public static function today(User $u): array
    {
        $allow = static::allowance($u);
        $shares = static::shares($u->id)->with('order.lines.item', 'order.mealShares.user')->orderBy('id')->get();
        $used = round((float) $shares->sum('amount'), 2);

        return [
            'on' => static::on() && ($allow > 0 || $used > 0),
            'allowance' => $allow, 'used' => $used, 'left' => max(0, round($allow - $used, 2)),
            'meals' => $shares->map(function ($s) use ($u) {
                $o = $s->order;
                $items = $o->lines->map(fn ($l) => rtrim(rtrim(number_format((float) $l->qty, 2), '0'), '.').'× '.$l->item?->name)->implode(', ');
                $others = $o->mealShares->where('user_id', '!=', $u->id)->map(fn ($x) => $x->user?->name)->filter()->implode(', ');
                if ($others !== '') {
                    $items .= ' · shared with '.$others.' (meal ৳'.number_format($o->subtotal).')';
                }

                return ['number' => $o->number, 'at' => $o->created_at->format('h:i A'), 'amount' => (float) $s->amount, 'items' => $items];
            })->values()->all(),
        ];
    }

    /** The branch's people with what is left of today's allowance (for the POS). */
    public static function branchStaff(int $locationId): array
    {
        $staff = User::with('role')->where('location_id', $locationId)->where('status', 'ACTIVE')->where(fn ($q) => $q->whereNull('account_type')->orWhere('account_type', '!=', 'MEMBER'))->orderBy('name')->get();
        $used = static::shares($staff->pluck('id')->all())->groupBy('user_id')->selectRaw('user_id, sum(amount) s')->pluck('s', 'user_id');

        return $staff->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'code' => $s->employee_code,
            'allowance' => static::allowance($s), 'used' => round((float) ($used[$s->id] ?? 0), 2)])
            ->filter(fn ($s) => $s['allowance'] > 0)->values()->all();
    }

    /** equal parts to the paisa: any left-over paisa goes to the first people */
    public static function split(float $value, int $people): array
    {
        $paisa = (int) round($value * 100);
        $out = [];
        for ($i = 0; $i < $people; $i++) {
            $out[] = (intdiv($paisa, $people) + ($i < $paisa % $people ? 1 : 0)) / 100;
        }

        return $out;
    }

    /** staffIds: who is eating (one or more) · lines: [[item_id, qty, note?]] */
    public static function create(User $cashier, array $staffIds, array $lines): PosOrder
    {
        if (! static::on()) {
            throw new BizException('Staff meals are switched off in Company settings.');
        }
        $shift = PosService::currentShift($cashier);
        if (! $shift) {
            throw new BizException('Open your cashier shift first.');
        }
        $staffIds = array_values(array_unique(array_filter(array_map('intval', $staffIds))));
        if (! $staffIds) {
            throw new BizException('Choose who is eating.');
        }
        $lines = array_values(array_filter($lines, fn ($l) => ! empty($l['item_id']) && (float) ($l['qty'] ?? 0) > 0));
        if (! $lines) {
            throw new BizException('Add items to the staff meal.');
        }

        $order = DB::transaction(function () use ($cashier, $staffIds, $lines, $shift) {
            // the lock stops two counters spending the same allowance at the same moment
            $found = User::lockForUpdate()->whereIn('id', $staffIds)->orderBy('id')->get()->keyBy('id');
            $staff = [];
            foreach ($staffIds as $id) {
                $p = $found[$id] ?? null;
                if (! $p || $p->status !== 'ACTIVE' || (int) $p->location_id !== (int) $shift->location_id) {
                    throw new BizException('Choose staff members of this branch.');
                }
                $staff[] = $p;
            }
            $items = [];
            $value = 0;
            foreach ($lines as $l) {
                $item = Item::where('type', 'MENU')->where('active', true)->findOrFail($l['item_id']);
                $qty = round((float) $l['qty'], 3);
                $items[] = ['item_id' => $item->id, 'qty' => $qty, 'price' => $item->sale_price, 'total' => round($qty * $item->sale_price, 2), 'note' => $l['note'] ?? null];
                $value = round($value + $qty * $item->sale_price, 2);
            }
            $parts = static::split($value, count($staff));
            $short = [];
            foreach ($staff as $i => $p) {
                $left = max(0, round(static::allowance($p) - static::used($p->id), 2));
                if ($parts[$i] > $left + 0.009) {
                    $short[] = $p->name.' has ৳'.number_format($left).' left';
                }
            }
            if ($short) {
                $each = count($staff) > 1 ? 'Each share of this ৳'.number_format($value).' meal is ৳'.number_format($parts[0], 2) : 'This meal is ৳'.number_format($value);
                throw new BizException($each.'. Not enough food allowance today: '.implode(', ', $short).'.');
            }
            $o = PosOrder::create([
                'number' => Numbering::next('POS', 'pos_orders'), 'location_id' => $shift->location_id, 'cashier_id' => $cashier->id, 'cashier_shift_id' => $shift->id,
                'order_type' => 'STAFF', 'status' => 'STAFF',
                'subtotal' => $value, 'discount' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => $value,
            ]);
            foreach ($items as $row) {
                $o->lines()->create($row);
            }
            foreach ($staff as $i => $p) {
                $o->mealShares()->create(['user_id' => $p->id, 'amount' => $parts[$i]]);
            }
            $cogs = PosService::useStock($o, 'STAFF_MEAL');
            if ($cogs > 0) {
                LedgerService::post('Staff meal '.$o->number.' · '.collect($staff)->pluck('name')->implode(', '), [
                    ['code' => '6620', 'debit' => $cogs, 'location_id' => $o->location_id],
                    ['code' => '1200', 'credit' => $cogs, 'location_id' => $o->location_id],
                ], $o, $o->location_id);
            }

            return $o->fresh(['lines.item', 'mealShares.user']);
        });
        foreach ($order->mealShares as $s) {
            if ($s->user_id === $cashier->id) {
                continue;
            }
            $day = static::today($s->user);
            $shared = $order->mealShares->count() > 1 ? 'your share of a ৳'.number_format($order->subtotal).' meal · ' : '';
            Notifier::send($s->user_id, '🍽 Staff meal ৳'.number_format($s->amount, 2), $shared.'৳'.number_format($day['left']).' left of today’s food allowance · '.$order->number, 'info', '/wallet');
        }

        return $order;
    }

    /** A wrong entry: the manager cancels it — stock and cost go back, the allowance is free again. */
    public static function cancel(PosOrder $o, User $u, string $reason): PosOrder
    {
        if (! $u->hasPerm('pos.void') || (! $u->isGroupWide() && (int) $u->location_id !== (int) $o->location_id)) {
            throw new BizException('Only the branch manager can cancel a staff meal.');
        }
        if ($o->status !== 'STAFF') {
            throw new BizException('This is not an active staff meal.');
        }
        if (! $reason) {
            throw new BizException('Give a reason.');
        }
        DB::transaction(function () use ($o, $reason) {
            $cogs = 0;
            $used = \App\Models\StockMovement::where('ref_type', 'PosOrder')->where('ref_id', $o->id)->where('type', 'STAFF_MEAL')->where('qty', '<', 0)->get();
            foreach ($used as $m) {
                StockService::move($m->location_id, $m->item_id, -$m->qty, 'STAFF_MEAL', $o, (float) $m->unit_cost, 'Cancelled '.$o->number);
                $cogs += -$m->qty * $m->unit_cost;
            }
            if ($cogs > 0.004) {
                LedgerService::post('Staff meal cancelled '.$o->number, [
                    ['code' => '1200', 'debit' => round($cogs, 2), 'location_id' => $o->location_id],
                    ['code' => '6620', 'credit' => round($cogs, 2), 'location_id' => $o->location_id],
                ], $o, $o->location_id);
            }
            $o->update(['status' => 'VOID', 'void_reason' => $reason]);
        });
        Audit::log('pos.staff_meal_cancel', $o, null, ['reason' => $reason, 'value' => $o->subtotal, 'staff' => $o->mealShares()->pluck('user_id')->all()]);

        return $o;
    }
}
