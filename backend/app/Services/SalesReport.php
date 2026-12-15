<?php

namespace App\Services;

use App\Models\BackupSale;
use App\Models\Location;
use App\Models\PosOrder;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Branch sales report: paid POS bills per branch and per day, with the money taken by each payment method.
 * Source "own" = this server's POS bills; "backup" = the bills a backup server received from the main server.
 * Only PAID bills are sales; cancelled bills and staff meals are counted apart and never added to the sales.
 */
class SalesReport
{
    /** branches this person may see: every one for head office, otherwise only their own */
    public static function branches(User $u, string $source): array
    {
        if ($source === 'backup') {
            $all = BackupSale::whereNotNull('branch')->distinct()->orderBy('branch')->pluck('branch')->all();

            return $u->isGroupWide() ? $all : array_values(array_intersect($all, [(string) $u->location?->name]));
        }
        if (! $u->isGroupWide()) {
            return $u->location ? [$u->location->name] : [];
        }

        return Location::where('type', 'BRANCH')->orWhereIn('id', PosOrder::select('location_id')->distinct())->orderBy('name')->pluck('name')->all();
    }

    /**
     * @return array{methods: array<int, string>, rows: array<string, array>, days: array<string, array>, total: array, cancelled: int, staff_meals: int}
     */
    public static function build(User $u, Carbon $from, Carbon $to, string $source, ?string $branch = null): array
    {
        $allowed = static::branches($u, $source);
        $pick = $branch !== null && $branch !== '' ? array_values(array_intersect($allowed, [$branch])) : $allowed;
        $out = ['methods' => [], 'rows' => [], 'days' => [], 'total' => static::blank(), 'cancelled' => 0, 'staff_meals' => 0];
        if (! $pick) {
            return $out;
        }

        foreach (static::bills($source, $from, $to, $pick, $u->isGroupWide() && $pick === $allowed) as $b) {
            if ($b['status'] !== 'PAID') {
                $out[$b['status'] === 'VOID' ? 'cancelled' : 'staff_meals']++;

                continue;
            }
            $day = $b['at']->toDateString();
            $out['rows'][$b['branch']] ??= static::blank();
            $out['days'][$day] ??= static::blank();
            foreach (['rows' => $b['branch'], 'days' => $day] as $part => $k) {
                static::add($out[$part][$k], $b);
            }
            static::add($out['total'], $b);
            foreach (array_keys($b['pay']) as $m) {
                $out['methods'][$m] = true;
            }
        }
        $out['methods'] = static::order(array_keys($out['methods']));
        ksort($out['rows']);
        ksort($out['days']);

        return $out;
    }

    /** one bill as plain numbers, from this server's POS or from the received backups */
    private static function bills(string $source, Carbon $from, Carbon $to, array $branches, bool $everyBranch): \Generator
    {
        if ($source === 'backup') {
            $q = BackupSale::whereBetween('sold_at', [$from, $to])->when(! $everyBranch, fn ($w) => $w->whereIn('branch', $branches));
            foreach ($q->lazyById(500) as $s) {
                $pay = [];
                foreach ($s->data['payments'] ?? [] as $p) {
                    $m = (string) ($p['method'] ?? '') ?: 'Other';
                    $pay[$m] = ($pay[$m] ?? 0) + (float) ($p['amount'] ?? 0);
                }
                yield ['branch' => (string) ($s->branch ?: '—'), 'status' => $s->status, 'at' => $s->sold_at, 'total' => (float) $s->total,
                    'discount' => (float) $s->discount, 'vat' => (float) $s->vat, 'pay' => $pay];
            }

            return;
        }
        $ids = $everyBranch ? null : Location::whereIn('name', $branches)->pluck('id');
        $q = PosOrder::with(['location:id,name', 'payments.paymentMethod:id,name'])->whereIn('status', ['PAID', 'VOID', 'STAFF'])
            ->whereRaw('coalesce(paid_at, created_at) between ? and ?', [$from, $to])->when($ids !== null, fn ($w) => $w->whereIn('location_id', $ids));
        foreach ($q->lazyById(500) as $o) {
            $pay = [];
            foreach ($o->payments as $p) {
                $m = (string) $p->paymentMethod?->name ?: 'Other';
                $pay[$m] = ($pay[$m] ?? 0) + (float) $p->amount;
            }
            yield ['branch' => (string) ($o->location?->name ?? '—'), 'status' => $o->status, 'at' => $o->paid_at ?? $o->created_at, 'total' => (float) $o->total,
                'discount' => (float) $o->discount, 'vat' => (float) $o->vat, 'pay' => $pay];
        }
    }

    private static function blank(): array
    {
        return ['bills' => 0, 'total' => 0.0, 'discount' => 0.0, 'vat' => 0.0, 'pay' => []];
    }

    private static function add(array &$t, array $b): void
    {
        $t['bills']++;
        $t['total'] += $b['total'];
        $t['discount'] += $b['discount'];
        $t['vat'] += $b['vat'];
        foreach ($b['pay'] as $m => $a) {
            $t['pay'][$m] = ($t['pay'][$m] ?? 0) + $a;
        }
    }

    /** Cash first, then card, then mobile money, then the rest */
    private static function order(array $methods): array
    {
        $rank = fn (string $m) => match (true) {
            stripos($m, 'cash') !== false => 0, stripos($m, 'card') !== false => 1,
            (bool) preg_match('/bkash|nagad|rocket|upay/i', $m) => 2, default => 3,
        };
        usort($methods, fn ($a, $b) => [$rank($a), strtolower($a)] <=> [$rank($b), strtolower($b)]);

        return $methods;
    }
}
