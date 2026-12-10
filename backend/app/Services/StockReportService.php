<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\Requisition;
use App\Models\StockCount;
use App\Models\StockMovement;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Branch daily ready-food stock report (the paper "ব্রাঞ্চের দৈনিক রেডি ফুড স্টক রিপোর্ট"):
 * per item — opening (C), requisition (E), new received (G), total I = C + G, sold by the software (K),
 * wasted (M), returned, should remain O = I − (K + M + return), counted (P), shortage R = O − P;
 * every quantity also as money at price B.
 */
class StockReportService
{
    /** Which items are on the report: central-kitchen (ready food) items unless a category is chosen. */
    public static function items(?string $category = null): Collection
    {
        return Item::where('active', true)
            ->when($category, fn ($q) => $q->where('category', $category), fn ($q) => $q->where('type', 'SEMI'))
            ->orderBy('category')->orderBy('name')->get();
    }

    public static function branch(int $locationId, string $date, ?string $category = null): array
    {
        $day = Carbon::parse($date)->startOfDay();
        $end = $day->copy()->endOfDay();
        $items = static::items($category);
        $ids = $items->pluck('id');

        $opening = StockMovement::where('location_id', $locationId)->whereIn('item_id', $ids)->where('created_at', '<', $day)
            ->groupBy('item_id')->selectRaw('item_id, sum(qty) q')->pluck('q', 'item_id');
        $today = StockMovement::where('location_id', $locationId)->whereIn('item_id', $ids)->whereBetween('created_at', [$day, $end])
            ->groupBy('item_id', 'type')->selectRaw('item_id, type, sum(qty) q')->get()->groupBy('item_id');
        $requested = Requisition::where('from_location_id', $locationId)->where('type', 'FOOD_ORDER')->whereNotIn('status', ['CANCELLED', 'REJECTED', 'DRAFT'])
            ->whereDate('needed_by', $day)->with('lines')->get()->flatMap->lines->groupBy('item_id')->map(fn ($l) => $l->sum('qty_requested'));
        $counted = StockCount::where('location_id', $locationId)->whereIn('item_id', $ids)->whereBetween('created_at', [$day, $end])
            ->orderBy('id')->get()->keyBy('item_id'); // the last count of the day wins

        $rows = [];
        foreach ($items as $it) {
            $mv = ($today[$it->id] ?? collect())->pluck('q', 'type');
            $c = round((float) ($opening[$it->id] ?? 0), 3);
            $e = round((float) ($requested[$it->id] ?? 0), 3);
            $g = round((float) ($mv['TRANSFER_IN'] ?? 0) + (float) ($mv['PURCHASE_IN'] ?? 0) + (float) ($mv['PRODUCTION_OUT'] ?? 0), 3);
            $k = round(-(float) ($mv['SALE'] ?? 0) - (float) ($mv['STAFF_MEAL'] ?? 0), 3); // used at the POS: sales + staff meals
            $m = round(-(float) ($mv['WASTAGE'] ?? 0), 3);
            $ret = round(-(float) ($mv['TRANSFER_OUT'] ?? 0), 3);
            $i = round($c + $g, 3);
            $o = round($i - ($k + $m + $ret), 3);
            $p = isset($counted[$it->id]) ? round((float) $counted[$it->id]->counted_qty, 3) : null;
            $short = $p !== null ? round($o - $p, 3) : null;
            if (! $c && ! $e && ! $g && ! $k && ! $m && ! $ret && $p === null) {
                continue; // nothing happened with this item at this branch
            }
            $b = (float) $it->last_price;
            $rows[] = [
                'item' => $it->name_bn ?: $it->name, 'item_en' => $it->name, 'unit' => $it->unit, 'price' => $b,
                'c' => $c, 'e' => $e, 'g' => $g, 'i' => $i, 'k' => $k, 'm' => $m, 'ret' => $ret, 'o' => $o, 'p' => $p, 'r' => $short,
                'cv' => $c * $b, 'ev' => $e * $b, 'gv' => $g * $b, 'iv' => $i * $b, 'kv' => $k * $b, 'mv' => $m * $b, 'retv' => $ret * $b,
                'pv' => $p !== null ? $p * $b : null, 'rv' => $short !== null ? $short * $b : null,
            ];
        }

        return ['location' => Location::find($locationId), 'date' => $day, 'rows' => $rows, 'totals' => static::totals($rows)];
    }

    public static function totals(array $rows): array
    {
        $t = [];
        foreach (['cv', 'ev', 'gv', 'iv', 'kv', 'mv', 'retv', 'pv', 'rv'] as $k) {
            $t[$k] = array_sum(array_map(fn ($r) => (float) ($r[$k] ?? 0), $rows));
        }

        return $t;
    }

    /** Every branch on one report: each branch's table, then the item totals for all branches. */
    public static function all(string $date, ?string $category = null): array
    {
        $branches = Location::where('type', 'BRANCH')->where('active', true)->orderBy('name')->get();
        $reports = $branches->map(fn ($l) => static::branch($l->id, $date, $category))->filter(fn ($r) => count($r['rows']))->values()->all();
        $sum = [];
        foreach ($reports as $rep) {
            foreach ($rep['rows'] as $row) {
                $key = $row['item_en'];
                if (! isset($sum[$key])) {
                    $sum[$key] = $row;
                    continue;
                }
                foreach (['c', 'e', 'g', 'i', 'k', 'm', 'ret', 'o', 'cv', 'ev', 'gv', 'iv', 'kv', 'mv', 'retv'] as $k) {
                    $sum[$key][$k] += $row[$k];
                }
                foreach (['p', 'r', 'pv', 'rv'] as $k) {
                    $sum[$key][$k] = $row[$k] === null && $sum[$key][$k] === null ? null : (float) $sum[$key][$k] + (float) $row[$k];
                }
            }
        }
        $sum = array_values($sum);

        return ['branches' => $reports, 'summary' => ['location' => null, 'date' => Carbon::parse($date), 'rows' => $sum, 'totals' => static::totals($sum)]];
    }
}
