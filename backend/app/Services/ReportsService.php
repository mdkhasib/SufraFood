<?php

namespace App\Services;

use App\Models\Item;
use App\Models\Location;
use App\Models\PosOrder;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Product sales and stock summary reports for the Reports menu. */
class ReportsService
{
    /** grouping keys for the product sales report */
    public const GROUPS = ['item' => 'Item', 'category' => 'Category', 'cashier' => 'Cashier', 'hour' => 'Hour of the day', 'type' => 'Order type'];

    /**
     * Paid POS bills: quantity and line amount per item / category / cashier / hour / order type.
     * Line amounts are before discount, VAT and service charge; the bill totals are given beside them.
     *
     * @return array{rows: array<string, array{qty: float, amount: float, bills: int}>, qty: float, amount: float, bills: int, billed: float, discount: float}
     */
    public static function productSales(User $u, Carbon $from, Carbon $to, string $group, ?string $branch = null): array
    {
        $names = SalesReport::branches($u, 'own');
        $names = $branch ? array_values(array_intersect($names, [$branch])) : $names;
        $out = ['rows' => [], 'qty' => 0.0, 'amount' => 0.0, 'bills' => 0, 'billed' => 0.0, 'discount' => 0.0];
        if (! $names) {
            return $out;
        }
        $locIds = Location::whereIn('name', $names)->pluck('id');
        $orders = PosOrder::where('status', 'PAID')->whereIn('location_id', $locIds)->whereRaw('coalesce(paid_at, created_at) between ? and ?', [$from, $to]);
        $out['bills'] = (clone $orders)->count();
        $out['billed'] = round((float) (clone $orders)->sum('total'), 2);
        $out['discount'] = round((float) (clone $orders)->sum('discount'), 2);

        $lines = DB::table('pos_order_lines as l')->join('pos_orders as o', 'o.id', '=', 'l.pos_order_id')->join('items as i', 'i.id', '=', 'l.item_id')
            ->leftJoin('users as c', 'c.id', '=', 'o.cashier_id')->whereIn('o.id', (clone $orders)->select('id'))
            ->select('l.qty', 'l.total', 'o.id as order_id', 'o.order_type', 'o.paid_at', 'o.created_at', 'i.name as item', 'i.category', 'c.name as cashier')->orderBy('l.id');
        $seen = [];
        foreach ($lines->cursor() as $l) {
            $key = match ($group) {
                'category' => $l->category ?: '—',
                'cashier' => $l->cashier ?: '—',
                'hour' => sprintf('%02d:00', Carbon::parse($l->paid_at ?? $l->created_at)->hour),
                'type' => str_replace('_', ' ', (string) $l->order_type),
                default => $l->item,
            };
            $out['rows'][$key] ??= ['qty' => 0.0, 'amount' => 0.0, 'bills' => 0];
            $out['rows'][$key]['qty'] += (float) $l->qty;
            $out['rows'][$key]['amount'] += (float) $l->total;
            if (! isset($seen[$key][$l->order_id])) {
                $seen[$key][$l->order_id] = true;
                $out['rows'][$key]['bills']++;
            }
            $out['qty'] += (float) $l->qty;
            $out['amount'] += (float) $l->total;
        }
        if ($group === 'hour') {
            ksort($out['rows']);
        } else {
            uasort($out['rows'], fn ($a, $b) => $b['amount'] <=> $a['amount']);
        }

        return $out;
    }

    /** places whose stock this person may see */
    public static function stockPlaces(User $u)
    {
        return Location::where('active', true)->where('type', '!=', 'OFFICE')->when(! $u->isGroupWide(), fn ($q) => $q->where('id', $u->location_id))->orderBy('name')->get();
    }

    /**
     * Per item at one place: opening, received, produced, used (sales, staff meals, production), wasted, sent out, adjusted, closing, closing value.
     *
     * @return array{rows: array<int, array<string, mixed>>, value: float, opening_value: float}
     */
    public static function stockSummary(int $locationId, Carbon $from, Carbon $to, ?string $category = null): array
    {
        $items = Item::where('type', '!=', 'MENU')->when($category, fn ($q) => $q->where('category', $category))->orderBy('category')->orderBy('name')->get()->keyBy('id');
        $opening = StockMovement::where('location_id', $locationId)->whereIn('item_id', $items->keys())->where('created_at', '<', $from)
            ->groupBy('item_id')->selectRaw('item_id, sum(qty) q')->pluck('q', 'item_id');
        $moves = StockMovement::where('location_id', $locationId)->whereIn('item_id', $items->keys())->whereBetween('created_at', [$from, $to])
            ->groupBy('item_id', 'type')->selectRaw('item_id, type, sum(qty) q')->get()->groupBy('item_id');
        $rows = [];
        $value = 0.0;
        $openingValue = 0.0;
        foreach ($items as $id => $it) {
            $m = ($moves[$id] ?? collect())->pluck('q', 'type')->map(fn ($q) => (float) $q);
            $open = round((float) ($opening[$id] ?? 0), 3);
            if (! $open && $m->isEmpty()) {
                continue;
            }
            $received = round(($m['PURCHASE_IN'] ?? 0) + ($m['TRANSFER_IN'] ?? 0) + ($m['OPENING'] ?? 0), 3);
            $produced = round($m['PRODUCTION_OUT'] ?? 0, 3);
            $used = round(-(($m['SALE'] ?? 0) + ($m['STAFF_MEAL'] ?? 0) + ($m['PRODUCTION_USE'] ?? 0)), 3);
            $wasted = round(-($m['WASTAGE'] ?? 0), 3);
            $sent = round(-($m['TRANSFER_OUT'] ?? 0), 3);
            $known = ['PURCHASE_IN', 'TRANSFER_IN', 'OPENING', 'PRODUCTION_OUT', 'SALE', 'STAFF_MEAL', 'PRODUCTION_USE', 'WASTAGE', 'TRANSFER_OUT'];
            $adjusted = round($m->except($known)->sum(), 3);
            $closing = round($open + $m->sum(), 3);
            $price = (float) $it->last_price;
            $value += $closing * $price;
            $openingValue += $open * $price;
            $rows[] = ['item' => $it->name, 'category' => $it->category, 'unit' => $it->unit, 'price' => $price, 'opening' => $open, 'received' => $received,
                'produced' => $produced, 'used' => $used, 'wasted' => $wasted, 'sent' => $sent, 'adjusted' => $adjusted, 'closing' => $closing, 'value' => round($closing * $price, 2)];
        }

        return ['rows' => $rows, 'value' => round($value, 2), 'opening_value' => round($openingValue, 2)];
    }
}
