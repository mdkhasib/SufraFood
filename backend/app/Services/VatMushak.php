<?php

namespace App\Services;

use App\Models\Location;
use App\Models\PosOrder;
use App\Models\User;
use App\Support\Features;
use Illuminate\Support\Carbon;

/**
 * Bangladesh VAT for POS bills: the tax invoice (Mushak-6.3 / মূসক-৬.৩ কর চালানপত্র) and the VAT sales register
 * (the sales side of Mushak-6.2 that feeds the monthly return, Mushak-9.1).
 * VAT is charged on the value after discount plus the service charge; supplementary duty (SD) is 0 for restaurant food.
 */
class VatMushak
{
    /** paid bills print as the tax invoice: the switch is on and the company BIN is entered */
    public static function on(): bool
    {
        return (bool) (int) Features::setting('vat.mushak_bill', 1) && static::bin() !== '';
    }

    /** the company's VAT registration number (BIN) */
    public static function bin(): string
    {
        return trim((string) Features::setting('company.vat_reg', ''));
    }

    /** value the VAT was charged on: item amount − discount + service charge */
    public static function taxable(PosOrder $o): float
    {
        return round((float) $o->subtotal - (float) $o->discount + (float) $o->service_charge, 2);
    }

    /** the VAT % of this bill, worked out from its own amounts (so old bills keep the rate they were sold at) */
    public static function rate(PosOrder $o): float
    {
        $base = static::taxable($o);
        $now = (float) Features::setting('pos.vat_percent', 5);
        if ($base <= 0) {
            return $now;
        }
        $rate = round((float) $o->vat / $base * 100, 1);

        return abs($rate - $now) < 0.3 ? $now : $rate; // paisa rounding on small bills
    }

    /**
     * The bill lines as the Mushak-6.3 table: each line's share of the taxable value and of the VAT.
     * The shares add up exactly to the bill (the last line takes the rounding).
     *
     * @return array<int, array{name: string, unit: string, qty: float, price: float, value: float, sd: float, vat: float, total: float}>
     */
    public static function lines(PosOrder $o): array
    {
        $o->loadMissing('lines.item');
        $base = static::taxable($o);
        $sub = (float) $o->subtotal;
        $out = [];
        $valueLeft = $base;
        $vatLeft = (float) $o->vat;
        $count = $o->lines->count();
        foreach ($o->lines->values() as $i => $l) {
            $last = $i === $count - 1;
            $value = $last ? round($valueLeft, 2) : round($sub > 0 ? (float) $l->total / $sub * $base : 0, 2);
            $vat = $last ? round($vatLeft, 2) : round($base > 0 ? $value / $base * (float) $o->vat : 0, 2);
            $valueLeft -= $value;
            $vatLeft -= $vat;
            $qty = (float) $l->qty;
            $out[] = ['name' => (string) $l->item?->name, 'unit' => (string) ($l->item?->unit ?: 'pcs'), 'qty' => $qty,
                'price' => $qty > 0 ? round($value / $qty, 2) : 0.0, 'value' => $value, 'sd' => 0.0, 'vat' => $vat, 'total' => round($value + $vat, 2)];
        }

        return $out;
    }

    /**
     * VAT sales register for the chosen days: every paid bill with its taxable value, SD and VAT, a day-by-day total
     * and the totals by VAT rate (the lines of the monthly return). Cancelled (void) bills are counted, not added.
     *
     * @return array{bills: array<int, array<string, mixed>>, days: array<string, array{bills: int, value: float, vat: float, total: float}>, rates: array<string, array{bills: int, value: float, vat: float}>, count: int, value: float, sd: float, vat: float, total: float, voids: int}
     */
    public static function register(User $u, Carbon $from, Carbon $to, ?string $branch = null): array
    {
        $names = SalesReport::branches($u, 'own');
        $names = $branch ? array_values(array_intersect($names, [$branch])) : $names;
        $out = ['bills' => [], 'days' => [], 'rates' => [], 'count' => 0, 'value' => 0.0, 'sd' => 0.0, 'vat' => 0.0, 'total' => 0.0, 'voids' => 0];
        if (! $names) {
            return $out;
        }
        $locIds = Location::whereIn('name', $names)->pluck('id');
        $inDays = fn ($q) => $q->whereIn('location_id', $locIds)->whereRaw('coalesce(paid_at, created_at) between ? and ?', [$from, $to]);
        $out['voids'] = PosOrder::where('status', 'VOID')->where($inDays)->count();
        $bills = PosOrder::with('location:id,name')->where('status', 'PAID')->where($inDays)->orderByRaw('coalesce(paid_at, created_at)')->orderBy('id');
        foreach ($bills->lazy(500) as $o) {
            $at = $o->paid_at ?? $o->created_at;
            $value = static::taxable($o);
            $vat = round((float) $o->vat, 2);
            $rate = static::rate($o);
            $out['bills'][] = ['id' => $o->id, 'number' => $o->number, 'at' => $at, 'branch' => $o->location?->name, 'buyer' => $o->buyer_name, 'buyer_bin' => $o->buyer_bin,
                'value' => $value, 'sd' => 0.0, 'rate' => $rate, 'vat' => $vat, 'total' => round((float) $o->total, 2)];
            $day = $at->toDateString();
            $out['days'][$day] ??= ['bills' => 0, 'value' => 0.0, 'vat' => 0.0, 'total' => 0.0];
            $out['days'][$day]['bills']++;
            $out['days'][$day]['value'] += $value;
            $out['days'][$day]['vat'] += $vat;
            $out['days'][$day]['total'] += (float) $o->total;
            $key = rtrim(rtrim(number_format($rate, 1), '0'), '.');
            $out['rates'][$key] ??= ['bills' => 0, 'value' => 0.0, 'vat' => 0.0];
            $out['rates'][$key]['bills']++;
            $out['rates'][$key]['value'] += $value;
            $out['rates'][$key]['vat'] += $vat;
            $out['count']++;
            $out['value'] += $value;
            $out['vat'] += $vat;
            $out['total'] += (float) $o->total;
        }
        ksort($out['rates'], SORT_NUMERIC);

        return $out;
    }
}
