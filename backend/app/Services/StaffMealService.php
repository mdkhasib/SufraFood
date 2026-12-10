<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Item;
use App\Models\PosOrder;
use App\Models\User;
use App\Support\Features;
use Illuminate\Support\Facades\DB;

/**
 * Staff meals. Everyone has a daily food allowance (company default, or their role's own figure) that starts again
 * every day — nothing is carried forward and it is not money in the wallet. The cashier puts the meal on the POS:
 * the kitchen gets a ticket and the stock is used by recipe, but it is NOT a sale (status STAFF, no payment, no VAT);
 * its food cost goes to the "Staff Meals" expense.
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

    /** menu value of the meals this person had on one day */
    public static function used(int $userId, $date = null): float
    {
        return round((float) PosOrder::where('staff_user_id', $userId)->where('status', 'STAFF')->whereDate('created_at', $date ?? today())->sum('subtotal'), 2);
    }

    /** What the staff member sees: allowance, eaten, left and the meals of the day. */
    public static function today(User $u): array
    {
        $allow = static::allowance($u);
        $orders = PosOrder::with('lines.item')->where('staff_user_id', $u->id)->where('status', 'STAFF')->whereDate('created_at', today())->orderBy('id')->get();
        $used = round((float) $orders->sum('subtotal'), 2);

        return [
            'on' => static::on() && ($allow > 0 || $used > 0),
            'allowance' => $allow, 'used' => $used, 'left' => max(0, round($allow - $used, 2)),
            'meals' => $orders->map(fn ($o) => [
                'number' => $o->number, 'at' => $o->created_at->format('h:i A'), 'amount' => (float) $o->subtotal,
                'items' => $o->lines->map(fn ($l) => rtrim(rtrim(number_format((float) $l->qty, 2), '0'), '.').'× '.$l->item?->name)->implode(', '),
            ])->values()->all(),
        ];
    }

    /** The branch's people with what is left of today's allowance (for the POS). */
    public static function branchStaff(int $locationId): array
    {
        $staff = User::with('role')->where('location_id', $locationId)->where('status', 'ACTIVE')->where(fn ($q) => $q->whereNull('account_type')->orWhere('account_type', '!=', 'MEMBER'))->orderBy('name')->get();
        $used = PosOrder::whereIn('staff_user_id', $staff->pluck('id'))->where('status', 'STAFF')->whereDate('created_at', today())
            ->groupBy('staff_user_id')->selectRaw('staff_user_id, sum(subtotal) s')->pluck('s', 'staff_user_id');

        return $staff->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'code' => $s->employee_code,
            'allowance' => static::allowance($s), 'used' => round((float) ($used[$s->id] ?? 0), 2)])
            ->filter(fn ($s) => $s['allowance'] > 0)->values()->all();
    }

    /** lines: [[item_id, qty, note?]] */
    public static function create(User $cashier, int $staffId, array $lines): PosOrder
    {
        if (! static::on()) {
            throw new BizException('Staff meals are switched off in Company settings.');
        }
        $shift = PosService::currentShift($cashier);
        if (! $shift) {
            throw new BizException('Open your cashier shift first.');
        }
        $lines = array_values(array_filter($lines, fn ($l) => ! empty($l['item_id']) && (float) ($l['qty'] ?? 0) > 0));
        if (! $lines) {
            throw new BizException('Add items to the staff meal.');
        }

        $order = DB::transaction(function () use ($cashier, $staffId, $lines, $shift) {
            // the lock stops two counters spending the same allowance at the same moment
            $staff = User::lockForUpdate()->find($staffId);
            if (! $staff || $staff->status !== 'ACTIVE' || (int) $staff->location_id !== (int) $shift->location_id) {
                throw new BizException('Choose a staff member of this branch.');
            }
            $items = [];
            $value = 0;
            foreach ($lines as $l) {
                $item = Item::where('type', 'MENU')->where('active', true)->findOrFail($l['item_id']);
                $qty = round((float) $l['qty'], 3);
                $items[] = ['item_id' => $item->id, 'qty' => $qty, 'price' => $item->sale_price, 'total' => round($qty * $item->sale_price, 2), 'note' => $l['note'] ?? null];
                $value = round($value + $qty * $item->sale_price, 2);
            }
            $allow = static::allowance($staff);
            $left = round($allow - static::used($staff->id), 2);
            if ($value > $left + 0.009) {
                throw new BizException($staff->name.' has ৳'.number_format(max(0, $left)).' left of today’s ৳'.number_format($allow).' food allowance. This meal is ৳'.number_format($value).'.');
            }
            $o = PosOrder::create([
                'number' => Numbering::next('POS', 'pos_orders'), 'location_id' => $shift->location_id, 'cashier_id' => $cashier->id, 'cashier_shift_id' => $shift->id,
                'order_type' => 'STAFF', 'status' => 'STAFF', 'staff_user_id' => $staff->id,
                'subtotal' => $value, 'discount' => 0, 'service_charge' => 0, 'vat' => 0, 'total' => $value,
            ]);
            foreach ($items as $row) {
                $o->lines()->create($row);
            }
            $cogs = PosService::useStock($o, 'STAFF_MEAL');
            if ($cogs > 0) {
                LedgerService::post('Staff meal '.$o->number.' · '.$staff->name, [
                    ['code' => '6620', 'debit' => $cogs, 'location_id' => $o->location_id],
                    ['code' => '1200', 'credit' => $cogs, 'location_id' => $o->location_id],
                ], $o, $o->location_id);
            }

            return $o->fresh(['lines.item', 'staff']);
        });
        if ($order->staff_user_id !== $cashier->id) {
            $day = static::today($order->staff);
            Notifier::send($order->staff_user_id, '🍽 Staff meal ৳'.number_format($order->subtotal), '৳'.number_format($day['left']).' left of today’s food allowance · '.$order->number, 'info', '/wallet');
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
        Audit::log('pos.staff_meal_cancel', $o, null, ['reason' => $reason, 'value' => $o->subtotal, 'staff' => $o->staff_user_id]);

        return $o;
    }
}
