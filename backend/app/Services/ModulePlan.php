<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\DiningTable;
use App\Models\Feature;
use App\Models\FeatureModule;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\PaymentMethod;
use App\Models\Recipe;
use App\Models\ShiftTemplate;
use App\Models\Stock;
use App\Models\StockCount;
use App\Models\User;
use App\Models\Vendor;
use App\Support\Features;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Start-up plan: the company starts the software one part at a time (POS → stock → manufacturing → purchase → accounting),
 * and every part that is started later links itself to the parts already running from its start day.
 * A stage only switches existing modules and features ON or OFF; no data is changed or removed.
 */
class ModulePlan
{
    /**
     * Stages in the order they are usually started.
     * needs: stages that must run first. modules: module master switches. features: switched ON in this order.
     *
     * @return array<string, array{name: string, needs: array<int, string>, modules: array<int, string>, features: array<int, string>, does: string, links: string}>
     */
    public static function stages(): array
    {
        return [
            'pos' => [
                'name' => 'POS (sales)', 'needs' => [], 'modules' => ['POS'], 'features' => ['pos.core', 'pos.kds'],
                'does' => 'Billing at the branches, kitchen display, table QR orders and every sales report.',
                'links' => 'Only sales are recorded. Stock and accounts are not touched until those parts are started.',
            ],
            'stock' => [
                'name' => 'Stock (inventory)', 'needs' => [], 'modules' => ['Inventory'], 'features' => ['inventory.stock', 'inventory.stock_count', 'inventory.wastage', 'inventory.auto_reorder'],
                'does' => 'Stock of every item at every branch, kitchen and warehouse: counts, wastage, low-stock alerts.',
                'links' => 'On the start day count the opening stock everywhere (Stock → count). From then every receipt, transfer and wastage changes the stock.',
            ],
            'manufacturing' => [
                'name' => 'Manufacturing (central kitchen)', 'needs' => ['stock'], 'modules' => ['Requisitions', 'Production', 'Dispatch'],
                'features' => ['req.food_order', 'req.raw_material', 'req.supplies', 'req.transfer', 'production.plan', 'dispatch.delivery', 'pos.recipe_deduction'],
                'does' => 'Branches order food from the central kitchen; the kitchen plans production, cooks and dispatches.',
                'links' => 'Production uses raw materials and adds ready food to the stock. When POS runs too, every sale takes its recipe’s ingredients out of the branch stock.',
            ],
            'purchase' => [
                'name' => 'Purchase', 'needs' => ['stock'], 'modules' => ['Purchase'],
                'features' => ['purchase.core', 'purchase.cash_advance', 'purchase.petty_cash', 'purchase.reimbursement', 'purchase.vendor_credit'],
                'does' => 'Purchase requests, buyers, cash advances, refunds and vendor bills.',
                'links' => 'Goods bought go into the stock at their buying price, so the stock value and the food cost follow real prices.',
            ],
            'accounting' => [
                'name' => 'Accounting', 'needs' => [], 'modules' => ['Accounting'], 'features' => ['acc.core'],
                'does' => 'Double-entry books: cash, bank, bKash, payables, expenses, profit & loss and balance sheet.',
                'links' => 'From the start day every sale, purchase, expense and salary is posted to the books by itself. Earlier days stay out: enter the opening balances on the start day.',
            ],
            'people' => [
                'name' => 'People & payroll', 'needs' => [], 'modules' => ['Shifts', 'Attendance', 'Leave', 'Payroll'],
                'features' => ['shifts.roster', 'attendance.gps_checkin', 'leave.request', 'payroll.run', 'payroll.payslip_mobile', 'payroll.advance_loan'],
                'does' => 'Shifts and roster, check-in by phone, leave and the monthly payroll.',
                'links' => 'Payroll uses the attendance from its start month. With accounting running, salaries are posted to the books.',
            ],
        ];
    }

    /** Running = its modules are ON and its first feature is ON. */
    public static function started(string $stage): bool
    {
        $s = static::stages()[$stage];
        foreach ($s['modules'] as $m) {
            if (! Features::moduleOn($m)) {
                return false;
            }
        }

        return (Features::all()[$s['features'][0]]['status'] ?? 'OFF') !== 'OFF';
    }

    public static function startedOn(string $stage): ?Carbon
    {
        $d = Features::setting('golive.'.$stage);

        return $d ? Carbon::parse($d) : null;
    }

    /**
     * What must be ready before (or soon after) a stage starts.
     *
     * @return array<int, array{label: string, value: string, ok: bool, route: ?string}>
     */
    public static function checks(string $stage): array
    {
        $branches = Location::where('type', 'BRANCH')->where('active', true)->count();

        return match ($stage) {
            'pos' => [
                static::check('Branches', $branches, $branches > 0, ['crud.index', 'locations']),
                static::check('Menu items with a price', Item::where('type', 'MENU')->where('active', true)->where('sale_price', '>', 0)->count(), null, ['crud.index', 'menu_items']),
                static::check('Payment methods', PaymentMethod::where('active', true)->count(), null, ['crud.index', 'payment_methods']),
                static::check('Dining tables', DiningTable::count(), true, ['crud.index', 'dining_tables']),
            ],
            'stock' => [
                static::check('Raw materials', Item::where('type', 'RAW')->where('active', true)->count(), null, ['crud.index', 'items']),
                static::check('Places with a stock count', StockCount::distinct()->count('location_id').' / '.Location::where('active', true)->whereNot('type', 'OFFICE')->count(), StockCount::exists(), 'inv.stock'),
            ],
            'manufacturing' => [
                static::check('Central kitchen', Location::where('type', 'CENTRAL_KITCHEN')->where('active', true)->count(), Location::where('type', 'CENTRAL_KITCHEN')->exists(), ['crud.index', 'locations']),
                static::check('Menu items with a recipe', Recipe::whereHas('item', fn ($q) => $q->where('type', 'MENU')->where('active', true))->count().' / '.Item::where('type', 'MENU')->where('active', true)->count(), Recipe::exists(), 'inv.recipes'),
            ],
            'purchase' => [
                static::check('Vendors', Vendor::count(), Vendor::exists(), ['crud.index', 'vendors']),
            ],
            'accounting' => [
                static::check('Money accounts (cash, bank, bKash …)', MoneyAccount::where('active', true)->count(), MoneyAccount::where('active', true)->exists(), ['crud.index', 'money_accounts']),
                static::check('Opening balances', ($o = static::openingEntry()) ? $o->date->format('d M Y') : 'not entered', (bool) $o, null),
            ],
            'people' => [
                static::check('Shift templates', ShiftTemplate::count(), ShiftTemplate::exists(), ['crud.index', 'shift_templates']),
                static::check('Staff', User::where('status', 'ACTIVE')->where('account_type', 'STAFF')->count(), true, ['crud.index', 'users']),
            ],
            default => [],
        };
    }

    /** @return array{label: string, value: string, ok: bool, route: string|array<int, string>|null} */
    private static function check(string $label, int|string $value, ?bool $ok, string|array|null $route): array
    {
        return ['label' => $label, 'value' => (string) $value, 'ok' => $ok ?? ((int) $value > 0), 'route' => $route];
    }

    /** Switch a stage ON: its modules, then its features in order. Refuses when a stage it needs is not running. */
    public static function start(string $stage, User $by): void
    {
        $s = static::stages()[$stage] ?? throw new BizException('Unknown part.');
        foreach ($s['needs'] as $need) {
            if (! static::started($need)) {
                throw new BizException('Start “'.static::stages()[$need]['name'].'” first.');
            }
        }
        DB::transaction(function () use ($s, $stage) {
            foreach ($s['modules'] as $m) {
                FeatureModule::where('name', $m)->update(['status' => 'ON']);
            }
            Features::flush();
            foreach ($s['features'] as $key) {
                $f = Feature::where('key', $key)->first();
                if (! $f || $f->status !== 'OFF') {
                    continue;
                }
                $missing = collect($f->depends_on ?? [])->filter(fn ($d) => ! Features::enabled($d, null, true))->values();
                if ($missing->isNotEmpty()) {
                    continue; // e.g. POS stock deduction waits until POS itself runs
                }
                $f->update(['status' => 'ON']);
                $f->locations()->sync([]);
                Features::flush();
            }
            if (! static::wasRunning($stage)) {
                Features::setSetting('golive.'.$stage, today()->toDateString());
            }
            Features::setSetting('golive.'.$stage.'.running', 1);
            Audit::log('plan.started', null, null, ['part' => $s['name']]);
        });
        Features::flush();
        // POS started after manufacturing: its recipe deduction can switch on now
        if ($stage === 'pos' && static::started('manufacturing')) {
            Feature::where('key', 'pos.recipe_deduction')->where('status', 'OFF')->update(['status' => 'ON']);
            Features::flush();
        }
    }

    /** Pause a stage: its modules go OFF (features keep their switches, nothing is deleted). Refuses while a running stage needs it. */
    public static function stop(string $stage, User $by): void
    {
        $s = static::stages()[$stage] ?? throw new BizException('Unknown part.');
        foreach (static::stages() as $k => $other) {
            if ($k !== $stage && in_array($stage, $other['needs'], true) && static::started($k)) {
                throw new BizException('Pause “'.$other['name'].'” first: it needs this part.');
            }
        }
        foreach ($s['modules'] as $m) {
            FeatureModule::where('name', $m)->update(['status' => 'OFF']);
        }
        Features::setSetting('golive.'.$stage.'.running', 0);
        Features::flush();
        Audit::log('plan.paused', null, null, ['part' => $s['name']]);
    }

    private static function wasRunning(string $stage): bool
    {
        return (bool) (int) Features::setting('golive.'.$stage.'.running', 0);
    }

    public static function openingEntry(): ?JournalEntry
    {
        return JournalEntry::where('memo', 'like', 'Opening balance%')->orderBy('date')->first();
    }

    /** What the stock on hand is worth now (raw materials and ready food at their last buying price). */
    public static function stockValue(): float
    {
        return round((float) Stock::join('items', 'items.id', '=', 'stocks.item_id')->where('items.type', '!=', 'MENU')->where('stocks.qty', '>', 0)
            ->sum(DB::raw('stocks.qty * items.last_price')), 2);
    }

    /**
     * Opening balances on the accounting start day: money in each cash / bank / bKash account and, optionally, the stock value,
     * against Owner equity / opening balance (3000).
     *
     * @param  array<int|string, float|string|null>  $amounts  money_account_id => amount
     */
    public static function postOpening(array $amounts, float $stockValue, string $date, User $by): JournalEntry
    {
        if (! LedgerService::enabled()) {
            throw new BizException('Start accounting first.');
        }
        $lines = [];
        $total = 0;
        foreach (MoneyAccount::where('active', true)->whereIn('id', array_keys($amounts))->get() as $ma) {
            $a = round((float) $amounts[$ma->id], 2);
            if ($a > 0) {
                $lines[] = LedgerService::moneyLine($ma, $a, 0, 'Opening balance');
                $total += $a;
            }
        }
        if ($stockValue > 0) {
            $lines[] = ['code' => '1200', 'debit' => round($stockValue, 2), 'memo' => 'Opening stock'];
            $total += round($stockValue, 2);
        }
        if ($total <= 0) {
            throw new BizException('Enter at least one amount.');
        }
        $lines[] = ['code' => '3000', 'credit' => round($total, 2)];
        $e = LedgerService::post('Opening balances', $lines, null, null, $date) ?? throw new BizException('Could not post the opening balances.');
        Audit::log('plan.opening', $e, null, ['total' => round($total, 2), 'date' => $date]);

        return $e;
    }
}
