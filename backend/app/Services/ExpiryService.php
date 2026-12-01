<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Item;
use App\Models\Location;
use App\Models\StockBatch;
use App\Models\User;
use App\Support\Features;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Products with an expiry date: each cooking / labelling makes a batch (production date → expiry date from the
 * item's shelf life). Labels are printed from the batch; staff are warned before a batch expires.
 */
class ExpiryService
{
    public static function expiryFor(Item $item, Carbon $producedAt): ?Carbon
    {
        return $item->shelf_life_hours ? $producedAt->copy()->addHours((int) $item->shelf_life_hours) : null;
    }

    public static function batch(int $locationId, Item $item, float $qty, $producedAt = null, string $source = 'LABEL', ?Model $ref = null, $expiresAt = null): StockBatch
    {
        if (! $item->has_expiry) {
            throw new BizException($item->name.' has no expiry date. Tick “Has an expiry date” on the item first.');
        }
        $produced = $producedAt ? Carbon::parse($producedAt) : now();
        $expires = $expiresAt ? Carbon::parse($expiresAt) : static::expiryFor($item, $produced);
        if (! $expires) {
            throw new BizException('Set the shelf life of '.$item->name.' (hours), or give the expiry date.');
        }
        if ($expires->lte($produced)) {
            throw new BizException('The expiry must be after the production date.');
        }

        return StockBatch::create([
            'batch_no' => static::nextNo($item, $produced), 'location_id' => $locationId, 'item_id' => $item->id, 'qty' => round($qty, 3),
            'produced_at' => $produced, 'expires_at' => $expires, 'source' => $source,
            'ref_type' => $ref ? class_basename($ref) : null, 'ref_id' => $ref?->getKey(), 'created_by' => auth()->id(),
        ]);
    }

    protected static function nextNo(Item $item, Carbon $at): string
    {
        $prefix = preg_replace('/[^A-Z0-9]/', '', strtoupper($item->code ?: 'IT')).'-'.$at->format('ymd');
        $n = StockBatch::where('batch_no', 'like', $prefix.'-%')->count() + 1;

        return $prefix.'-'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
    }

    /** Finished = used up; discarded = thrown away (booked as wastage at the batch's location). */
    public static function close(StockBatch $b, User $u, string $how, ?float $qty = null): StockBatch
    {
        if ($b->status !== 'ACTIVE') {
            throw new BizException('This batch is already '.strtolower($b->status).'.');
        }
        if ($how === 'DISCARDED') {
            $q = round($qty ?? (float) $b->qty, 3);
            if ($q > 0) {
                $mv = StockService::move($b->location_id, $b->item_id, -$q, 'WASTAGE', $b, null, 'Expired batch '.$b->batch_no);
                $amt = round($q * $mv->unit_cost, 2);
                LedgerService::post('Expired '.$b->item->name.' '.$b->batch_no, [['code' => '5100', 'debit' => $amt, 'location_id' => $b->location_id], ['code' => '1200', 'credit' => $amt, 'location_id' => $b->location_id]], $mv, $b->location_id);
            }
        }
        $b->update(['status' => $how === 'DISCARDED' ? 'DISCARDED' : 'FINISHED']);
        Audit::log('batch.'.strtolower($b->status), $b);

        return $b;
    }

    /** Every minute (ops:tick): warn once when an active batch is about to expire or has expired. */
    public static function alerts(): int
    {
        $days = max(0, (int) Features::setting('expiry.alert_days', 2));
        $n = 0;
        foreach (StockBatch::with('item', 'location')->where('status', 'ACTIVE')->where('expiry_alerted', false)->whereNotNull('expires_at')
            ->where('expires_at', '<=', now()->addDays($days))->get() as $b) {
            $people = collect([$b->location?->manager_id])->merge(Notifier::usersWithPerm('inventory.view', $b->location_id)->pluck('id'))->filter()->unique()->all();
            $expired = $b->expires_at->isPast();
            Notifier::send($people, ($expired ? '⛔ Expired: ' : '⏰ Expires soon: ').$b->item->name, $b->batch_no.' · '.$b->location?->name.' · '.($expired ? 'expired ' : 'expires ').$b->expires_at->format('d M h:i A'), 'warning', '/expiry');
            $b->update(['expiry_alerted' => true]);
            $n++;
        }

        return $n;
    }
}
