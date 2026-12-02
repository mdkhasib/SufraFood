<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\Asset;
use App\Models\AssetDepreciation;
use App\Models\AssetMovement;
use App\Models\MoneyAccount;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fixed assets: register (optionally paid from a money account → Dr 1500 Fixed Assets), monthly depreciation
 * (straight line or declining balance → Dr 6700 Depreciation / Cr 1590 Accumulated depreciation), move between
 * locations / people, repair, lost, and sale / write-off (gain → 4900, loss → 6700). Every asset has a barcode label.
 */
class AssetService
{
    public const CATEGORIES = ['Kitchen equipment', 'Refrigeration', 'Furniture & fixtures', 'Electrical & AC', 'Electronics & IT', 'Vehicles', 'Generator & power', 'Crockery & utensils', 'Other'];

    public const STATUS = ['ACTIVE' => 'In use', 'REPAIR' => 'Under repair', 'DISPOSED' => 'Sold / written off', 'LOST' => 'Lost / missing'];

    public static function nextCode(): string
    {
        $last = Asset::where('code', 'like', 'AST-%')->orderByDesc('id')->value('code');
        $n = $last ? (int) substr($last, 4) + 1 : 1;
        do {
            $code = 'AST-'.str_pad((string) $n++, 5, '0', STR_PAD_LEFT);
        } while (Asset::where('code', $code)->exists());

        return $code;
    }

    /**
     * d: name, category, location_id, custodian_id?, vendor_id?, serial_no?, purchase_date, cost, salvage_value?, useful_life_months?,
     *    method (SL|DB), db_rate?, notes?, code?, pay: NONE | OPENING | <money_account_id>
     */
    public static function create(User $by, array $d): Asset
    {
        $cost = round((float) ($d['cost'] ?? 0), 2);
        if (trim((string) ($d['name'] ?? '')) === '' || $cost <= 0) {
            throw new BizException('Give the asset a name and its cost.');
        }
        $salvage = round(max(0, (float) ($d['salvage_value'] ?? 0)), 2);
        if ($salvage >= $cost) {
            throw new BizException('The salvage (scrap) value must be less than the cost.');
        }
        $method = ($d['method'] ?? 'SL') === 'DB' ? 'DB' : 'SL';
        $life = max(1, (int) ($d['useful_life_months'] ?? 60));
        $rate = $method === 'DB' ? max(1, min(100, (float) ($d['db_rate'] ?? 20))) : null;
        $date = Carbon::parse($d['purchase_date'] ?? today());
        $code = trim((string) ($d['code'] ?? '')) ?: static::nextCode();
        if (Asset::where('code', $code)->exists()) {
            throw new BizException('Asset code '.$code.' is already used.');
        }
        $pay = (string) ($d['pay'] ?? 'NONE');

        return DB::transaction(function () use ($by, $d, $cost, $salvage, $method, $life, $rate, $date, $code, $pay) {
            $a = Asset::create([
                'code' => $code, 'name' => trim($d['name']), 'category' => $d['category'] ?? null, 'location_id' => $d['location_id'] ?? null,
                'custodian_id' => $d['custodian_id'] ?? null, 'vendor_id' => $d['vendor_id'] ?? null, 'serial_no' => $d['serial_no'] ?? null,
                'purchase_date' => $date->toDateString(), 'cost' => $cost, 'salvage_value' => $salvage, 'useful_life_months' => $life,
                'method' => $method, 'db_rate' => $rate, 'notes' => $d['notes'] ?? null, 'created_by' => $by->id,
            ]);
            if ($pay === 'OPENING' || ctype_digit($pay)) {
                $credit = $pay === 'OPENING' ? ['code' => '3000', 'credit' => $cost] : LedgerService::moneyLine(MoneyAccount::findOrFail((int) $pay), 0, $cost, $code);
                if (ctype_digit($pay)) {
                    LedgerService::ensureFunds(MoneyAccount::find((int) $pay), $cost);
                }
                LedgerService::post('Asset '.$code.' · '.$a->name, [['code' => '1500', 'debit' => $cost, 'location_id' => $a->location_id], $credit], $a, $a->location_id, $date);
                $a->update(['posted' => true]);
            }
            static::log($a, 'ADD', $by, null, $a->location_id, 'Registered · ৳'.number_format($cost));

            return $a;
        });
    }

    public static function log(Asset $a, string $type, ?User $by, ?int $from, ?int $to, ?string $note = null): void
    {
        AssetMovement::create(['asset_id' => $a->id, 'type' => $type, 'from_location_id' => $from, 'to_location_id' => $to, 'user_id' => $by?->id, 'note' => $note]);
    }

    /** depreciation of one month at the asset's current book value (never below the salvage value) */
    public static function monthlyAmount(Asset $a): float
    {
        $room = round($a->cost - $a->accumulated - $a->salvage_value, 2);
        if ($room <= 0) {
            return 0;
        }
        $amt = $a->method === 'DB'
            ? ($a->cost - $a->accumulated) * ((float) $a->db_rate / 100) / 12
            : ($a->cost - $a->salvage_value) / max(1, $a->useful_life_months);

        return round(min($room, $amt), 2);
    }

    /**
     * Depreciate every asset in use up to and including $period (YYYY-MM): catches up missed months, never twice for one
     * month. One journal per month and location. Returns [months => n, amount => ৳, assets => n].
     */
    public static function runUpTo(string $period, ?User $by = null): array
    {
        $end = Carbon::createFromFormat('Y-m-d', $period.'-01')->endOfMonth();
        if ($end->gt(now()->endOfMonth())) {
            throw new BizException('You cannot depreciate a month that has not started.');
        }
        $byMonth = []; // period => location => amount
        $count = 0;
        $total = 0;
        DB::transaction(function () use ($end, &$byMonth, &$count, &$total) {
            foreach (Asset::whereIn('status', ['ACTIVE', 'REPAIR', 'LOST'])->where('purchase_date', '<=', $end->toDateString())->lockForUpdate()->get() as $a) {
                if ($a->status === 'LOST') {
                    continue;
                }
                $m = $a->last_period ? Carbon::createFromFormat('Y-m-d', $a->last_period.'-01')->addMonth() : $a->purchase_date->copy()->startOfMonth();
                $did = false;
                while ($m->lte($end)) {
                    $p = $m->format('Y-m');
                    $amt = static::monthlyAmount($a);
                    if ($amt > 0 && ! AssetDepreciation::where('asset_id', $a->id)->where('period', $p)->exists()) {
                        $a->accumulated = round($a->accumulated + $amt, 2);
                        AssetDepreciation::create(['asset_id' => $a->id, 'period' => $p, 'amount' => $amt, 'book_value' => $a->bookValue()]);
                        $byMonth[$p][$a->location_id ?? 0] = round(($byMonth[$p][$a->location_id ?? 0] ?? 0) + $amt, 2);
                        $total += $amt;
                        $did = true;
                    }
                    $a->last_period = $p;
                    $m->addMonth();
                }
                $a->save();
                $count += $did ? 1 : 0;
            }
            foreach ($byMonth as $p => $locs) {
                $lines = [];
                foreach ($locs as $loc => $amt) {
                    $lines[] = ['code' => '6700', 'debit' => $amt, 'location_id' => $loc ?: null];
                    $lines[] = ['code' => '1590', 'credit' => $amt, 'location_id' => $loc ?: null];
                }
                $je = LedgerService::post('Depreciation '.Carbon::createFromFormat('Y-m', $p)->format('M Y'), $lines, null, null, Carbon::createFromFormat('Y-m-d', $p.'-01')->endOfMonth());
                if ($je) {
                    AssetDepreciation::where('period', $p)->whereNull('journal_entry_id')->update(['journal_entry_id' => $je->id]);
                }
            }
        });
        if ($by) {
            Audit::log('assets.depreciate', null, null, ['up_to' => $period, 'amount' => round($total, 2), 'assets' => $count]);
        }

        return ['months' => count($byMonth), 'amount' => round($total, 2), 'assets' => $count];
    }

    /** move to another location and / or person */
    public static function transfer(Asset $a, User $by, ?int $locationId, ?int $custodianId, ?string $note = null): Asset
    {
        if (in_array($a->status, ['DISPOSED', 'LOST'])) {
            throw new BizException('This asset is '.strtolower(static::STATUS[$a->status]).'.');
        }
        $from = $a->location_id;
        $moved = $locationId && $locationId !== $from;
        $a->update(['location_id' => $locationId ?: $from, 'custodian_id' => $custodianId]);
        static::log($a, $moved ? 'TRANSFER' : 'CUSTODIAN', $by, $from, $a->location_id, trim(($a->custodian?->name ? 'With '.$a->custodian->name.' · ' : '').(string) $note, ' ·'));

        return $a->fresh();
    }

    public static function setStatus(Asset $a, User $by, string $status, ?string $note = null): Asset
    {
        if (! in_array($status, ['ACTIVE', 'REPAIR', 'LOST'])) {
            throw new BizException('Unknown status.');
        }
        if ($a->status === 'DISPOSED') {
            throw new BizException('This asset was already sold / written off.');
        }
        $type = ['ACTIVE' => 'BACK', 'REPAIR' => 'REPAIR', 'LOST' => 'LOST'][$status];
        $a->update(['status' => $status]);
        static::log($a, $type, $by, $a->location_id, $a->location_id, $note);

        return $a;
    }

    /** a physical check: "I saw it here" (e.g. scanning the label during the yearly asset count) */
    public static function check(Asset $a, User $by, ?string $note = null): void
    {
        static::log($a, 'CHECK', $by, $a->location_id, $a->location_id, $note ?: 'Seen');
    }

    /** sell or write off: removes cost and depreciation; the difference is a gain (4900) or a loss (6700) */
    public static function dispose(Asset $a, User $by, float $amount, ?int $moneyAccountId, ?string $note = null): Asset
    {
        if ($a->status === 'DISPOSED') {
            throw new BizException('Already sold / written off.');
        }
        $amount = round(max(0, $amount), 2);
        if ($amount > 0 && ! $moneyAccountId) {
            throw new BizException('Choose where the sale money went.');
        }
        DB::transaction(function () use ($a, $by, $amount, $moneyAccountId, $note) {
            $book = $a->bookValue();
            $gain = round($amount - $book, 2);
            $lines = [];
            if ($amount > 0) {
                $lines[] = LedgerService::moneyLine(MoneyAccount::findOrFail($moneyAccountId), $amount, 0, $a->code);
            }
            if ($a->accumulated > 0) {
                $lines[] = ['code' => '1590', 'debit' => $a->accumulated, 'location_id' => $a->location_id];
            }
            if ($a->posted) {
                $lines[] = ['code' => '1500', 'credit' => $a->cost, 'location_id' => $a->location_id];
                if ($gain > 0) {
                    $lines[] = ['code' => '4900', 'credit' => $gain, 'location_id' => $a->location_id];
                } elseif ($gain < 0) {
                    $lines[] = ['code' => '6700', 'debit' => -$gain, 'location_id' => $a->location_id];
                }
            } else {
                // never capitalised: only the depreciation already booked and the sale money are settled
                $rest = round($amount + $a->accumulated, 2);
                if ($rest > 0) {
                    $lines[] = ['code' => '4900', 'credit' => $rest, 'location_id' => $a->location_id];
                }
            }
            LedgerService::post(($amount > 0 ? 'Asset sold ' : 'Asset written off ').$a->code.' · '.$a->name, $lines, $a, $a->location_id);
            $a->update(['status' => 'DISPOSED', 'disposed_at' => today(), 'disposal_amount' => $amount, 'disposal_note' => $note]);
            static::log($a, 'DISPOSE', $by, $a->location_id, null, ($amount > 0 ? 'Sold ৳'.number_format($amount) : 'Written off').' · book value ৳'.number_format($book).($note ? ' · '.$note : ''));
        });

        return $a->fresh();
    }

    /** totals for the register header */
    public static function summary($q): array
    {
        $all = (clone $q)->get(['cost', 'accumulated', 'status']);
        $live = $all->whereNotIn('status', ['DISPOSED']);

        return ['count' => $live->count(), 'cost' => round($live->sum('cost'), 2), 'accumulated' => round($live->sum('accumulated'), 2),
            'book' => round($live->sum('cost') - $live->sum('accumulated'), 2), 'repair' => $all->where('status', 'REPAIR')->count(), 'lost' => $all->where('status', 'LOST')->count()];
    }
}
