<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\CashierShift;
use App\Models\Item;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\User;
use App\Support\Delivery;
use App\Support\Features;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PosService
{
    public static function currentShift(User $u): ?CashierShift
    {
        return CashierShift::where('cashier_id', $u->id)->whereNull('closed_at')->latest('id')->first();
    }

    public static function openShift(User $u, float $openingCash, ?int $locationId = null): CashierShift
    {
        if (! $u->hasPerm('pos.sell')) {
            throw new BizException('POS is not enabled for you.');
        }
        if (static::currentShift($u)) {
            throw new BizException('You already have an open shift.');
        }
        $loc = $locationId && $u->isGroupWide() ? $locationId : $u->location_id;
        if (Location::find($loc)?->type !== 'BRANCH') {
            throw new BizException('POS works at branches only.');
        }

        return CashierShift::create(['location_id' => $loc, 'cashier_id' => $u->id, 'opened_at' => now(), 'opening_cash' => $openingCash]);
    }

    /** data: order_type, dining_table_id?, customer_phone?, discount?, lines[[item_id, qty, note?]] */
    public static function createOrder(User $u, array $data): PosOrder
    {
        $shift = static::currentShift($u);
        if (! $shift) {
            throw new BizException('Open your cashier shift first.');
        }
        $lines = array_values(array_filter($data['lines'] ?? [], fn ($l) => ! empty($l['item_id']) && (float) ($l['qty'] ?? 0) > 0));
        if (! $lines) {
            throw new BizException('Add items to the order.');
        }
        // home delivery from the counter: needs the customer's phone + address; it then goes to the delivery board
        $delivery = ($data['order_type'] ?? 'DINE_IN') === 'DELIVERY' && Delivery::on();
        $cust = $delivery ? DeliveryService::customerFields($data) : ['customer_phone' => $data['customer_phone'] ?? null];

        $extra = static::waiterAndReferral($data, $shift->location_id);

        $order = DB::transaction(function () use ($u, $data, $shift, $lines, $delivery, $cust, $extra) {
            $o = PosOrder::create(array_merge($cust, $extra, [
                'number' => Numbering::next('POS', 'pos_orders'), 'location_id' => $shift->location_id, 'cashier_id' => $u->id,
                'cashier_shift_id' => $shift->id, 'order_type' => $data['order_type'] ?? 'DINE_IN',
                'dining_table_id' => ($data['order_type'] ?? 'DINE_IN') === 'DINE_IN' ? ($data['dining_table_id'] ?? null) : null,
            ], $delivery ? ['source' => 'POS', 'payment_mode' => 'COD', 'delivery_status' => 'COOKING'] : []));
            $sub = 0;
            foreach ($lines as $l) {
                $item = Item::where('type', 'MENU')->findOrFail($l['item_id']);
                $qty = (float) $l['qty'];
                $o->lines()->create(['item_id' => $item->id, 'qty' => $qty, 'price' => $item->sale_price, 'total' => round($qty * $item->sale_price, 2), 'note' => $l['note'] ?? null]);
                $sub += $qty * $item->sale_price;
            }
            static::price($o, $u, $sub, (float) ($data['discount'] ?? 0));

            return $o->fresh('lines.item');
        });
        if ($delivery) {
            DeliveryService::afterPlaced($order, $u);
        }

        return $order;
    }

    /** optional waiter (staff of this branch) and referral member (mobile number / scanned card) of an order */
    public static function waiterAndReferral(array $data, int $locationId): array
    {
        $out = [];
        if (array_key_exists('waiter_id', $data)) {
            $wid = (int) ($data['waiter_id'] ?? 0);
            if ($wid && ! User::where('id', $wid)->where('location_id', $locationId)->where('status', 'ACTIVE')->exists()) {
                throw new BizException('That waiter does not work at this branch.');
            }
            $out['waiter_id'] = $wid ?: null;
        }
        if (array_key_exists('referral', $data)) {
            $raw = trim((string) ($data['referral'] ?? ''));
            if ($raw === '') {
                $out += ['referral_user_id' => null, 'referral_phone' => null, 'referral_mode' => null];
            } else {
                $m = MemberService::referrer($raw);
                if (! $m) {
                    throw new BizException('No member with the referral number '.$raw.'.');
                }
                $out += ['referral_user_id' => $m->id, 'referral_phone' => $m->phone, 'referral_mode' => MemberService::mode($data['referral_mode'] ?? 'GUEST')];
            }
        }

        return $out;
    }

    /**
     * Change an open bill at the counter: items (a waiter's order before its KOT, or more food for a running table),
     * dine-in / takeaway / home delivery, table, waiter, customer, discount and the referral member.
     * Items already in the kitchen can be reduced only by someone with "POS void"; new items go straight to the kitchen
     * when the bill's KOT was already sent, otherwise they wait for "Send waiter's KOT".
     */
    public static function updateOrder(PosOrder $o, User $u, array $data): PosOrder
    {
        if ($o->status !== 'OPEN') {
            throw new BizException('This bill is already '.strtolower($o->status).'.');
        }
        $here = $u->isGroupWide() || (int) $u->location_id === (int) $o->location_id || (int) static::currentShift($u)?->location_id === (int) $o->location_id;
        if (! $u->hasPerm('pos.sell') || ! $here) {
            throw new BizException('Only the branch cashier can change this bill.');
        }
        $type = in_array($data['order_type'] ?? $o->order_type, ['DINE_IN', 'TAKEAWAY', 'DELIVERY'], true) ? ($data['order_type'] ?? $o->order_type) : $o->order_type;
        $want = [];
        foreach ((array) ($data['lines'] ?? []) as $l) {
            if (! empty($l['item_id'])) {
                $want[(int) $l['item_id']] = ($want[(int) $l['item_id']] ?? 0) + max(0, round((float) ($l['qty'] ?? 0), 3));
            }
        }
        if (! array_filter($want)) {
            throw new BizException('A bill needs at least one item. Void it instead.');
        }

        return DB::transaction(function () use ($o, $u, $data, $type, $want) {
            $o = PosOrder::lockForUpdate()->find($o->id);
            $lines = $o->lines()->get();
            $removed = [];
            foreach (array_unique(array_merge(array_keys($want), $lines->pluck('item_id')->all())) as $itemId) {
                $mine = $lines->where('item_id', $itemId);
                $sent = $mine->where('kot_status', '!=', 'HOLD');
                $sentQty = round((float) $sent->sum('qty'), 3);
                $target = round((float) ($want[$itemId] ?? 0), 3);
                if ($target + 0.0005 < $sentQty) {
                    if (! $u->hasPerm('pos.void')) {
                        throw new BizException(($mine->first()?->item?->name ?? 'An item').' is already in the kitchen: only a manager can take it off the bill.');
                    }
                    $cut = $sentQty - $target;
                    foreach ($sent->sortByDesc('id') as $l) {
                        if ($cut <= 0.0005) {
                            break;
                        }
                        $take = min($cut, (float) $l->qty);
                        $left = round((float) $l->qty - $take, 3);
                        $left > 0.0005 ? $l->update(['qty' => $left, 'total' => round($left * $l->price, 2)]) : $l->delete();
                        $cut -= $take;
                    }
                    $removed[] = ($mine->first()?->item?->name ?? '#'.$itemId).' −'.rtrim(rtrim(number_format($sentQty - $target, 2), '0'), '.');
                    $sentQty = $target;
                }
                // the not-yet-sent part is rebuilt from what the cashier wants now
                $mine->where('kot_status', 'HOLD')->each->delete();
                $extra = round($target - $sentQty, 3);
                if ($extra > 0.0005) {
                    $item = Item::where('type', 'MENU')->find($itemId) ?? throw new BizException('An item is no longer on the menu — refresh.');
                    $note = $mine->where('kot_status', 'HOLD')->first()?->note;
                    $o->lines()->create(['item_id' => $item->id, 'qty' => $extra, 'price' => $item->sale_price, 'total' => round($extra * $item->sale_price, 2), 'note' => $note,
                        'kot_status' => $o->kot_sent ? 'NEW' : 'HOLD']);
                }
            }

            // dine-in / takeaway / home delivery
            $head = ['order_type' => $type, 'dining_table_id' => $type === 'DINE_IN' ? (($data['dining_table_id'] ?? $o->dining_table_id) ?: null) : null];
            if (array_key_exists('customer_phone', $data)) {
                $head['customer_phone'] = trim((string) $data['customer_phone']) ?: null;
            }
            $wasDelivery = (bool) $o->delivery_status;
            if ($type === 'DELIVERY' && Delivery::on()) {
                $head += DeliveryService::customerFields(array_merge($o->only('customer_phone', 'customer_name', 'delivery_address', 'delivery_area', 'delivery_note'), array_filter($data, fn ($v) => $v !== null)));
                if (! $wasDelivery) {
                    $head += ['payment_mode' => 'COD', 'delivery_status' => $o->lines()->whereIn('kot_status', ['NEW', 'HOLD'])->exists() ? 'COOKING' : 'READY'];
                }
            } elseif ($wasDelivery) {
                if ($o->rider_id) {
                    throw new BizException('A rider already has this delivery: take it back on the delivery board first.');
                }
                $head += ['delivery_status' => null, 'payment_mode' => null];
            }
            $o->update($head + static::waiterAndReferral($data, $o->location_id));
            $sub = (float) $o->lines()->sum('total');
            static::price($o, $u, $sub, (float) ($data['discount'] ?? $o->manualDiscount()));
            if ($type === 'DELIVERY' && ! $wasDelivery && Delivery::on()) {
                DeliveryService::afterPlaced($o->fresh(), $u);
            }
            if ($removed) {
                Audit::log('pos.reduce', $o, null, ['removed' => $removed]);
            }

            return $o->fresh(['lines.item', 'table', 'waiter', 'referrer']);
        });
    }

    /**
     * $discount = the cashier's own discount (checked against their limit). The member discount (owner eating, or the
     * owner's friends / family) is added on top from Company settings → commission rates; "discount" holds both,
     * "member_discount" the member part.
     */
    public static function price(PosOrder $o, User $u, float $sub, float $discount): void
    {
        $discount = max(0, $discount);
        $member = min(max(0, $sub - $discount), MemberService::memberDiscount($o));
        if ($discount > $sub) {
            throw new BizException('Discount is more than the bill.');
        }
        $pct = $sub > 0 ? $discount / $sub * 100 : 0;
        $limit = $u->is_super_admin ? 100 : (float) ($u->discount_limit ?? 0);
        if ($pct > $limit + 0.001) {
            throw new BizException('Discount '.round($pct, 1).'% is above your limit of '.$limit.'%. Ask the manager.');
        }
        $member = static::checkCaps($sub, $discount, $member);
        $net = $sub - $discount - $member;
        $sc = round($net * (float) Features::setting('pos.service_charge_percent', 0) / 100, 2);
        $vat = round(($net + $sc) * (float) Features::setting('pos.vat_percent', 5) / 100, 2);
        $o->update(['subtotal' => round($sub, 2), 'discount' => round($discount + $member, 2), 'member_discount' => round($member, 2), 'service_charge' => $sc, 'vat' => $vat, 'total' => round($net + $sc + $vat, 2)]);
    }

    /**
     * Company limits for every bill, for everyone (Super Admin too — they change the limit in Company settings):
     * the cashier's discount + the member discount together may not go above "Maximum discount on one bill" (% and ৳).
     * A member discount alone that is above the limit is cut down to it; then the cashier's own discount must fit.
     * Returns the member discount to use.
     */
    public static function checkCaps(float $sub, float $manual, float $member): float
    {
        if ($sub <= 0) {
            return 0;
        }
        $maxPct = static::maxDiscountPercent();
        $maxAmt = max(0, (float) Features::setting('pos.max_discount_amount', 0));
        $cap = $sub * $maxPct / 100;
        if ($maxAmt > 0) {
            $cap = min($cap, $maxAmt);
        }
        $cap = round($cap, 2);
        $member = round(min($member, $cap), 2);
        if ($manual + $member > $cap + 0.009) {
            $what = $member > 0 ? ' (your ৳'.number_format($manual, 2).' + member ৳'.number_format($member, 2).')' : '';
            throw new BizException('Total discount ৳'.number_format($manual + $member, 2).$what.' is above the company limit of ৳'.number_format($cap, 2)
                .' ('.rtrim(rtrim(number_format($maxPct, 2), '0'), '.').'%'.($maxAmt > 0 ? ', at most ৳'.number_format($maxAmt, 0) : '').' a bill). Lower the discount.');
        }

        return $member;
    }

    public static function maxDiscountPercent(): float
    {
        return max(0, min(100, (float) Features::setting('pos.max_total_discount_percent', 30)));
    }

    /** payments: [[payment_method_id, amount, reference?]] — cash may exceed (change is given back). */
    public static function pay(PosOrder $o, User $u, array $payments, $at = null): PosOrder
    {
        if ($o->status !== 'OPEN') {
            throw new BizException('Order is already '.strtolower($o->status).'.');
        }
        $payments = array_values(array_filter($payments, fn ($p) => (float) ($p['amount'] ?? 0) > 0));
        $sum = array_sum(array_map(fn ($p) => (float) $p['amount'], $payments));
        if ($sum + 0.009 < $o->total) {
            throw new BizException('Paid ৳'.number_format($sum, 2).' is less than total ৳'.number_format($o->total, 2).'.');
        }
        $change = round($sum - $o->total, 2);
        $at = $at ? Carbon::parse($at) : now();
        // a QR (table) bill or a bill with no shift is paid into the shift of the cashier who takes the money
        if ((in_array($o->source, ['QR', 'WAITER']) || ! $o->cashier_shift_id) && ($s = static::currentShift($u)) && $s->location_id === $o->location_id) {
            $o->update(['cashier_id' => $u->id, 'cashier_shift_id' => $s->id]);
        }
        DB::transaction(function () use ($o, $payments, $change, $at) {
            $moneyLines = [];
            foreach ($payments as $p) {
                $pm = PaymentMethod::findOrFail($p['payment_method_id']);
                $amt = (float) $p['amount'];
                if ($change > 0 && $pm->type === 'CASH') {
                    $take = min($change, $amt);
                    $amt -= $take;
                    $change -= $take;
                }
                if ($amt <= 0) {
                    continue;
                }
                if ($pm->type === 'MFS' && empty($p['reference'])) {
                    throw new BizException('Enter the '.$pm->name.' transaction ID.');
                }
                PosPayment::create(['pos_order_id' => $o->id, 'payment_method_id' => $pm->id, 'amount' => round($amt, 2), 'reference' => $p['reference'] ?? null]);
                $moneyLines[] = LedgerService::moneyLine(LedgerService::moneyAccountFor($pm->id, $o->location_id), round($amt, 2), 0, $o->number);
            }
            if ($change > 0.009) {
                throw new BizException('Only cash can be overpaid.');
            }
            $cogs = static::useStock($o, 'SALE');
            $loc = $o->location_id;
            $lines = array_merge($moneyLines, [
                ['code' => '4000', 'credit' => round($o->subtotal - $o->discount, 2), 'location_id' => $loc],
                ['code' => '4200', 'credit' => $o->service_charge, 'location_id' => $loc],
                ['code' => '2300', 'credit' => $o->vat, 'location_id' => $loc],
            ]);
            if ($cogs > 0) {
                $lines[] = ['code' => '5000', 'debit' => round($cogs, 2), 'location_id' => $loc];
                $lines[] = ['code' => '1200', 'credit' => round($cogs, 2), 'location_id' => $loc];
            }
            LedgerService::post('POS sale '.$o->number, $lines, $o, $loc, $at);
            $o->update(['status' => 'PAID', 'paid_at' => $at] + ($o->delivery_status && $o->delivery_status !== 'DELIVERED' ? ['payment_mode' => 'PREPAID'] : []));
        });

        WalletService::shareOrder($o->fresh()); // profit share on pushed products → staff wallets
        MemberService::payCommission($o->fresh()); // referral commission → the member's wallet

        return $o->fresh('lines.item', 'payments.paymentMethod');
    }

    /** Take the recipe's raw materials out of the branch stock; returns their cost. */
    public static function useStock(PosOrder $o, string $type): float
    {
        $cost = 0;
        if (Features::enabled('pos.recipe_deduction', $o->location_id) && Features::enabled('inventory.stock', $o->location_id, true)) {
            foreach ($o->lines()->with('item.recipe.lines.item')->get() as $l) {
                $recipe = $l->item->recipe;
                if (! $recipe) {
                    continue;
                }
                foreach ($recipe->lines as $rl) {
                    $q = round($rl->qty * $l->qty / max(0.001, $recipe->yield_qty), 3);
                    if ($q < 0.001) {
                        continue;
                    }
                    StockService::move($o->location_id, $rl->item_id, -$q, $type, $o, null, $o->number);
                    $cost += $q * $rl->item->last_price;
                }
            }
        }

        return round($cost, 2);
    }

    public static function void(PosOrder $o, User $u, string $reason): PosOrder
    {
        if ($o->status === 'STAFF') {
            return StaffMealService::cancel($o, $u, $reason);
        }
        if (! $u->hasPerm('pos.void')) {
            throw new BizException('Only a manager can void orders.');
        }
        if ($o->status !== 'OPEN') {
            throw new BizException('Only unpaid orders can be voided.');
        }
        if (! $reason) {
            throw new BizException('Give a reason.');
        }
        $o->update(['status' => 'VOID', 'void_reason' => $reason]);
        Audit::log('pos.void', $o, null, ['reason' => $reason, 'total' => $o->total]);

        return $o;
    }

    public static function closeShift(CashierShift $s, User $u, float $counted): CashierShift
    {
        if ($s->cashier_id !== $u->id && ! $u->hasPerm('pos.void')) {
            throw new BizException('Not your shift.');
        }
        if ($s->closed_at) {
            throw new BizException('Shift already closed.');
        }
        if (PosOrder::where('cashier_shift_id', $s->id)->where('status', 'OPEN')->whereNull('delivery_status')->exists()) {
            throw new BizException('Settle or void open orders first.');
        }
        // unpaid home deliveries stay on the delivery board; whoever receives the rider's cash settles them
        PosOrder::where('cashier_shift_id', $s->id)->where('status', 'OPEN')->whereNotNull('delivery_status')->update(['cashier_shift_id' => null]);
        $cash = (float) PosPayment::whereHas('order', fn ($q) => $q->where('cashier_shift_id', $s->id)->where('status', 'PAID'))
            ->whereHas('paymentMethod', fn ($q) => $q->where('type', 'CASH'))->sum('amount');
        $expected = round($s->opening_cash + $cash, 2);
        $diff = round($counted - $expected, 2);
        $s->update(['closed_at' => now(), 'expected_cash' => $expected, 'counted_cash' => $counted, 'difference' => $diff]);
        if (abs($diff) >= 1) {
            Notifier::send(array_filter([Location::find($s->location_id)?->manager_id]), 'Cash difference ৳'.number_format($diff, 2), $u->name.' closed shift · expected ৳'.number_format($expected).' counted ৳'.number_format($counted), 'warning', '/pos/shifts');
        }

        return $s;
    }

    public static function daySummary(int $locationId, $date): array
    {
        $orders = PosOrder::where('location_id', $locationId)->where('status', 'PAID')->whereDate('paid_at', $date)->get();
        $byMethod = PosPayment::whereIn('pos_order_id', $orders->pluck('id'))->with('paymentMethod')->get()
            ->groupBy(fn ($p) => $p->paymentMethod->name)->map(fn ($g) => round($g->sum('amount'), 2));

        $staff = PosOrder::where('location_id', $locationId)->where('status', 'STAFF')->whereDate('created_at', $date)->get();

        return [
            // staff meals are shown beside the sales, never inside them
            'staff_meals' => $staff->count(), 'staff_value' => round($staff->sum('subtotal'), 2),
            'orders' => $orders->count(), 'by_type' => $orders->countBy('order_type')->all(),
            'gross' => round($orders->sum('subtotal'), 2), 'discount' => round($orders->sum('discount'), 2),
            'service_charge' => round($orders->sum('service_charge'), 2), 'vat' => round($orders->sum('vat'), 2),
            'total' => round($orders->sum('total'), 2), 'by_method' => $byMethod->all(),
        ];
    }
}
