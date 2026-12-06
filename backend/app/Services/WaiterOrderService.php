<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\PosOrder;
use App\Models\Task;
use App\Models\User;
use App\Support\Features;
use Illuminate\Support\Facades\DB;

/**
 * Waiter app: a waiter takes the order at one of their tables (Table waiters) → it lands on the cashier's POS as an
 * open bill "KOT not sent" → the cashier checks it and sends the KOT → the branch kitchen screen cooks it → when the
 * kitchen marks it ready the waiter is told and gets a "serve table X" task.
 */
class WaiterOrderService
{
    public static function on(): bool
    {
        return (bool) (int) Features::setting('pos.waiter_orders', 1) && Features::enabled('pos.core', null, true);
    }

    public static function tablesFor(User $u)
    {
        return DiningTable::with('location')->where('active', true)->whereHas('waiters', fn ($q) => $q->where('users.id', $u->id))->orderBy('id')->get();
    }

    public static function isWaiter(User $u): bool
    {
        return static::on() && DiningTable::whereHas('waiters', fn ($q) => $q->where('users.id', $u->id))->exists();
    }

    /** lines: [[item_id, qty, note?]] — added to the table's open bill, or a new one. */
    public static function place(User $u, DiningTable $t, array $lines, ?string $note = null, ?int $guests = null, ?string $referral = null, ?string $referralMode = null): PosOrder
    {
        if (! static::on()) {
            throw new BizException('Waiter orders are switched off in Company settings.');
        }
        if (! $t->waiters()->where('users.id', $u->id)->exists()) {
            throw new BizException('Table '.$t->name.' is not one of your tables. Ask the branch manager.');
        }
        $lines = array_values(array_filter($lines, fn ($l) => ! empty($l['item_id']) && (float) ($l['qty'] ?? 0) > 0));
        if (! $lines) {
            throw new BizException('Add items to the order.');
        }
        $direct = (bool) (int) Features::setting('pos.waiter_direct_kot', 0);
        // a member's card scanned by the waiter: the bill pays them commission
        $ref = trim((string) $referral) !== '' ? PosService::waiterAndReferral(['referral' => $referral, 'referral_mode' => $referralMode], $t->location_id) : [];
        $note = trim(mb_substr((string) $note, 0, 200));

        $o = DB::transaction(function () use ($u, $t, $lines, $note, $direct, $ref) {
            $o = PosOrder::where('dining_table_id', $t->id)->where('status', 'OPEN')->where('order_type', 'DINE_IN')
                ->where('created_at', '>=', now()->subHours(8))->lockForUpdate()->latest('id')->first();
            if (! $o) {
                [$owner, $shiftId] = QrOrderService::owner($t->location_id);
                $o = PosOrder::create([
                    'number' => Numbering::next('POS', 'pos_orders'), 'location_id' => $t->location_id, 'cashier_id' => $owner, 'cashier_shift_id' => $shiftId,
                    'order_type' => 'DINE_IN', 'source' => 'WAITER', 'dining_table_id' => $t->id, 'waiter_id' => $u->id,
                ]);
            } elseif (! $o->waiter_id) {
                $o->update(['waiter_id' => $u->id]);
            }
            if ($ref) {
                $o->update($ref);
            }
            $add = 0;
            foreach ($lines as $i => $l) {
                $item = Item::where('type', 'MENU')->where('active', true)->find((int) $l['item_id']) ?? throw new BizException('An item is no longer on the menu — refresh.');
                $q = round((float) $l['qty'], 3);
                $lineNote = trim(mb_substr((string) ($l['note'] ?? ''), 0, 120));
                if ($i === 0 && $note !== '') {
                    $lineNote = trim('🧑‍🍳 '.$note.($lineNote ? ' · '.$lineNote : ''));
                }
                $o->lines()->create(['item_id' => $item->id, 'qty' => $q, 'price' => $item->sale_price, 'total' => round($q * $item->sale_price, 2), 'note' => $lineNote ?: null, 'kot_status' => $direct ? 'NEW' : 'HOLD']);
                $add += $q * $item->sale_price;
            }
            PosService::price($o, $o->cashier ?? User::find($o->cashier_id), round($o->subtotal + $add, 2), $o->manualDiscount());
            $o->update(['kot_sent' => $direct]);

            return $o->fresh(['lines.item', 'table']);
        });
        $items = collect($lines)->map(fn ($l) => rtrim(rtrim(number_format((float) $l['qty'], 2), '0'), '.').'× '.Item::find($l['item_id'])?->name)->implode(', ');
        Notifier::send(Notifier::usersWithPerm('pos.sell', $t->location_id)->pluck('id')->push($o->cashier_id)->filter()->unique()->all(),
            '🧑‍🍳 '.($direct ? 'Waiter order' : 'Send KOT').' · Table '.$t->name, $u->name.': '.$items.' · '.$o->number, 'warning', '/pos');

        return $o;
    }

    /** The cashier sends the waiter's items to the kitchen. */
    public static function sendKot(PosOrder $o, User $cashier): PosOrder
    {
        if (! $cashier->hasPerm('pos.sell') || (! $cashier->isGroupWide() && $cashier->location_id !== $o->location_id)) {
            throw new BizException('Only the branch cashier can send this KOT.');
        }
        $n = $o->lines()->where('kot_status', 'HOLD')->update(['kot_status' => 'NEW']);
        if (! $n) {
            throw new BizException('Nothing waiting to go to the kitchen.');
        }
        $o->update(['kot_sent' => true]);
        if ($o->waiter_id) {
            Notifier::send($o->waiter_id, '🍳 In the kitchen · Table '.$o->table?->name, $o->number.' · KOT sent by '.$cashier->name, 'info', '/tasks');
        }

        return $o->fresh(['lines.item', 'table']);
    }

    /** Kitchen finished a dine-in order: the waiter who took it (else the table's waiters) gets a "serve" task. */
    public static function serveTask(PosOrder $o): void
    {
        if (! $o->dining_table_id || $o->lines()->whereIn('kot_status', ['NEW', 'HOLD'])->exists()) {
            return;
        }
        if (Task::where('linked_type', 'Serve')->where('linked_id', $o->id)->whereIn('status', ['ASSIGNED', 'STARTED'])->exists()) {
            return;
        }
        $o->loadMissing('table', 'lines.item');
        $who = $o->waiter_id ? [$o->waiter_id] : ($o->table ? $o->table->waiters()->where('status', 'ACTIVE')->pluck('users.id')->all() : []);
        $items = $o->lines->where('kot_status', 'READY')->map(fn ($l) => rtrim(rtrim(number_format((float) $l->qty, 2), '0'), '.').'× '.$l->item?->name)->implode(', ');
        foreach ($who as $uid) {
            Task::create([
                'title' => 'Serve Table '.$o->table?->name, 'title_bn' => 'টেবিল '.$o->table?->name.' এ খাবার দিন',
                'description' => $items.' · '.$o->number, 'assignee_id' => $uid, 'location_id' => $o->location_id, 'priority' => 'URGENT',
                'due_at' => now()->addMinutes(5), 'linked_type' => 'Serve', 'linked_id' => $o->id, 'notify_on_done' => false,
            ]);
        }
        if ($who) {
            Notifier::send($who, '✅ Food ready · Table '.$o->table?->name, $items.' — collect it from the kitchen and serve', 'success', '/tasks');
        }
    }

    /** What the waiter sees: their tables with the open bill and the kitchen state of each item. */
    public static function board(User $u): array
    {
        return static::tablesFor($u)->map(function ($t) {
            $o = PosOrder::with('lines.item', 'waiter')->where('dining_table_id', $t->id)->where('status', 'OPEN')->where('created_at', '>=', now()->subHours(8))->latest('id')->first();

            return ['id' => $t->id, 'name' => $t->name, 'seats' => $t->seats, 'branch' => $t->location?->name,
                'order' => $o ? ['id' => $o->id, 'number' => $o->number, 'total' => (float) $o->total, 'waiter' => $o->waiter?->name, 'kot_sent' => (bool) $o->kot_sent,
                    'items' => $o->lines->map(fn ($l) => ['name' => $l->item?->name, 'qty' => (float) $l->qty, 'state' => $l->kot_status, 'note' => $l->note])->values()] : null];
        })->values()->all();
    }
}
