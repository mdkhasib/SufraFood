<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\User;
use App\Services\ModulePlan;
use App\Services\ReportsService;
use App\Services\SalesBackup;
use App\Services\SalesReport;
use App\Services\VatMushak;
use App\Support\Delivery;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Reports menu: every sales, stock, manufacturing, purchase, financial and people report in one place. */
class ReportsController extends Controller
{
    /**
     * Report tiles by group: [title, what it shows, route, can open, start-up part it belongs to].
     *
     * @return array<string, array<int, array{0: string, 1: string, 2: string|array<int, string>, 3: bool, 4: string}>>
     */
    public static function tiles(User $u): array
    {
        $p = fn (string ...$perms) => $u->hasAnyPerm($perms);

        return [
            'Sales' => [
                ['Branch sales report', 'Each branch and each day: cash, card, bKash, Nagad and the total.', 'pos.sales_report', $p('pos.report'), 'pos'],
                ['Product sales', 'What sells: quantity and money by item, category, cashier, hour or order type.', 'reports.products', $p('pos.report'), 'pos'],
                ['VAT sales register (Mushak)', 'Every paid bill with value, SD and VAT for the monthly VAT return (Mushak-9.1).', 'reports.vat', $p('pos.report'), 'pos'],
                ['Day summary', 'One day at every branch: bills, discount, VAT, payment methods.', 'pos.summary', $p('pos.void', 'reports.management', 'acc.view') && $u->featureOn('pos.core'), 'pos'],
                ['Home delivery report', 'Delivery orders, riders and cash collected.', 'delivery.report', Delivery::on() && $p('delivery.manage', 'payroll.manage', 'delivery.order'), 'pos'],
                ['Sales backup', 'Bills received from the main server.', 'backup.index', SalesBackup::canView($u), 'pos'],
            ],
            'Stock' => [
                ['Stock summary', 'Opening, received, used, wasted and closing stock with its value, for any days.', 'reports.stock', $p('inventory.view', 'reports.management') && $u->featureOn('inventory.stock'), 'stock'],
                ['Stock on hand', 'What is in stock now at each place.', 'inv.stock', $p('inventory.view'), 'stock'],
                ['Stock movements', 'Every stock in and out, line by line.', 'inv.movements', $p('inventory.view'), 'stock'],
                ['Ready food stock report', 'Daily branch ready-food sheet: received, sold, wasted, counted, short.', 'inv.ready', $p('inventory.view', 'reports.management') && $u->featureOn('inventory.stock'), 'stock'],
                ['Expiry & labels', 'Batches that expire soon.', 'expiry.index', $p('inventory.view', 'production.work', 'production.manage'), 'stock'],
            ],
            'Manufacturing' => [
                ['Production', 'Central kitchen production orders and what they used.', 'prod.index', $p('production.manage', 'production.work'), 'manufacturing'],
                ['Recipes & food cost', 'Ingredients and cost of each menu item.', 'inv.recipes', $p('production.manage') || ($p('inventory.manage') && $u->featureOn('production.plan')), 'manufacturing'],
            ],
            'Purchase' => [
                ['Purchase board', 'Purchase requests, buyers and what was bought.', 'pur.index', $p('purchase.manage', 'purchase.buy'), 'purchase'],
                ['Vendor bills', 'What each vendor is owed and what was paid.', 'pur.bills', $p('acc.view', 'purchase.manage') && $u->featureOn('purchase.vendor_credit'), 'purchase'],
            ],
            'Financial' => [
                ['Profit & loss', 'Income and expenses, per branch too.', ['acc.report', 'pnl'], $p('acc.view'), 'accounting'],
                ['Balance sheet', 'Assets, liabilities and equity on a day.', ['acc.report', 'bs'], $p('acc.view'), 'accounting'],
                ['Trial balance', 'Debit and credit of every account.', ['acc.report', 'tb'], $p('acc.view'), 'accounting'],
                ['Day book', 'Every journal entry of the chosen days.', ['acc.report', 'daybook'], $p('acc.view'), 'accounting'],
                ['Expenses', 'Expenses by branch and type.', 'acc.expenses', $p('acc.view'), 'accounting'],
                ['Cash, bank & bKash balances', 'The money in each account now.', 'acc.index', $p('acc.view'), 'accounting'],
            ],
            'People' => [
                ['Attendance report', 'Present, late, absent and overtime by person.', 'attendance.report', $p('attendance.team_view', 'attendance.manage'), 'people'],
                ['Payroll', 'Monthly salary runs and payslips.', 'payroll', $p('payroll.manage', 'acc.manage') && $u->featureOn('payroll.run'), 'people'],
            ],
        ];
    }

    /** someone who may open at least one report */
    public static function canView(User $u): bool
    {
        return collect(static::tiles($u))->flatten(1)->contains(fn ($t) => $t[3]) || $u->hasPerm('reports.management');
    }

    public function index(Request $r): View
    {
        abort_unless(static::canView($r->user()), 403);
        $parts = collect(ModulePlan::stages())->map(fn ($s, $k) => ['name' => $s['name'], 'running' => ModulePlan::started($k)]);

        return view('reports.index', ['tiles' => static::tiles($r->user()), 'parts' => $parts]);
    }

    public function products(Request $r): View
    {
        $r->validate(['month' => 'nullable|date_format:Y-m', 'from' => 'nullable|date', 'to' => 'nullable|date', 'branch' => 'nullable|string|max:120', 'group' => 'nullable|in:'.implode(',', array_keys(ReportsService::GROUPS))]);
        [$from, $to, $month] = $this->days($r);
        $group = $r->input('group', 'item');

        return view('reports.products', [
            'report' => ReportsService::productSales($r->user(), $from, $to, $group, $r->input('branch')),
            'branches' => SalesReport::branches($r->user(), 'own'), 'from' => $from, 'to' => $to, 'month' => $month, 'group' => $group,
        ]);
    }

    public function vat(Request $r): View
    {
        $r->validate(['month' => 'nullable|date_format:Y-m', 'from' => 'nullable|date', 'to' => 'nullable|date', 'branch' => 'nullable|string|max:120', 'view' => 'nullable|in:days,bills']);
        [$from, $to, $month] = $this->days($r);

        return view('reports.vat', [
            'report' => VatMushak::register($r->user(), $from, $to, $r->input('branch')),
            'branches' => SalesReport::branches($r->user(), 'own'), 'from' => $from, 'to' => $to, 'month' => $month,
            'show' => $r->input('view', 'days'), 'bin' => VatMushak::bin(), 'mushakOn' => VatMushak::on(),
        ]);
    }

    public function stock(Request $r): View
    {
        abort_unless($r->user()->featureOn('inventory.stock'), 403, 'Stock is not started yet.');
        $r->validate(['month' => 'nullable|date_format:Y-m', 'from' => 'nullable|date', 'to' => 'nullable|date', 'location' => 'nullable|integer', 'category' => 'nullable|string|max:80']);
        [$from, $to, $month] = $this->days($r);
        $places = ReportsService::stockPlaces($r->user());
        $loc = $places->firstWhere('id', $r->integer('location')) ?? $places->first();

        return view('reports.stock', [
            'report' => $loc ? ReportsService::stockSummary($loc->id, $from, $to, $r->input('category')) : ['rows' => [], 'value' => 0, 'opening_value' => 0],
            'places' => $places, 'place' => $loc, 'from' => $from, 'to' => $to, 'month' => $month,
            'categories' => Item::where('type', '!=', 'MENU')->whereNotNull('category')->distinct()->orderBy('category')->pluck('category'),
        ]);
    }

    /** a month (default this month) or a from–to range */
    private function days(Request $r): array
    {
        if ($r->filled('from') || $r->filled('to')) {
            $from = Carbon::parse($r->input('from', $r->input('to')))->startOfDay();
            $to = Carbon::parse($r->input('to', $r->input('from')))->endOfDay();
            if ($to->lt($from)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }

            return [$from, $to, null];
        }
        $month = $r->input('month', now()->format('Y-m'));
        $from = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();

        return [$from, $from->copy()->endOfMonth(), $month];
    }
}
