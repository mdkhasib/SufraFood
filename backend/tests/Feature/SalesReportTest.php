<?php

namespace Tests\Feature;

use App\Models\BackupSale;
use App\Models\BackupSource;
use App\Models\PosOrder;
use Illuminate\Support\Carbon;

/** POS → Branch sales report: per branch and per day, by payment method, only for the roles that may see it. */
class SalesReportTest extends GroupOpsTestCase
{
    /** paid bills of the month per branch, and the money per payment method, straight from the tables */
    private function expected(?int $locationId = null): array
    {
        $from = now()->startOfMonth();
        $to = now()->endOfMonth();
        $paid = PosOrder::with('payments.paymentMethod', 'location')->where('status', 'PAID')
            ->whereRaw('coalesce(paid_at, created_at) between ? and ?', [$from, $to])
            ->when($locationId, fn ($q) => $q->where('location_id', $locationId))->get();
        $pay = [];
        foreach ($paid as $o) {
            foreach ($o->payments as $p) {
                $pay[$p->paymentMethod->name] = ($pay[$p->paymentMethod->name] ?? 0) + (float) $p->amount;
            }
        }

        return ['bills' => $paid->count(), 'total' => round((float) $paid->sum('total'), 2), 'pay' => $pay, 'branches' => $paid->pluck('location.name')->unique()->count()];
    }

    public function test_head_office_sees_every_branch_with_cash_card_and_mobile_money(): void
    {
        $want = $this->expected();
        $this->assertGreaterThan(0, $want['bills'], 'the demo data has sales this month');

        $view = $this->actingAs($this->u('SA-0001'))->get(route('pos.sales_report'))->assertOk()->assertSee('Day by day')->viewData('report');

        $this->assertSame($want['bills'], $view['total']['bills']);
        $this->assertEqualsWithDelta($want['total'], $view['total']['total'], 0.01);
        $this->assertCount($want['branches'], $view['rows']);
        foreach ($want['pay'] as $m => $a) {
            $this->assertEqualsWithDelta($a, $view['total']['pay'][$m], 0.01, $m);
        }
        $this->assertEqualsWithDelta($view['total']['total'], array_sum($view['total']['pay']), 0.05, 'the payment methods add up to the sales');
        $this->assertSame('Cash', $view['methods'][0]);
        $this->assertSame($view['total']['bills'], array_sum(array_column($view['days'], 'bills')));
    }

    public function test_a_branch_manager_sees_only_the_own_branch(): void
    {
        $manager = $this->u('E-2001');
        $want = $this->expected($manager->location_id);
        $other = PosOrder::where('location_id', '!=', $manager->location_id)->with('location')->first()->location->name;

        $view = $this->actingAs($manager)->get(route('pos.sales_report'))->assertOk()->viewData('report');
        $this->assertSame([$manager->location->name], array_keys($view['rows']));
        $this->assertSame($want['bills'], $view['total']['bills']);

        $view = $this->get(route('pos.sales_report', ['branch' => $other]))->assertOk()->viewData('report');
        $this->assertSame(0, $view['total']['bills']);
    }

    public function test_cashiers_do_not_see_the_report(): void
    {
        $this->actingAs($this->u('E-2011'))->get(route('pos.sales_report'))->assertForbidden();
    }

    public function test_month_or_dates_choose_the_days(): void
    {
        $this->actingAs($this->u('SA-0001'));
        $day = Carbon::parse(PosOrder::where('status', 'PAID')->max('paid_at'))->toDateString();
        $one = PosOrder::where('status', 'PAID')->whereDate('paid_at', $day)->count();

        $view = $this->get(route('pos.sales_report', ['from' => $day, 'to' => $day]))->assertOk()->viewData('report');
        $this->assertSame($one, $view['total']['bills']);
        $this->assertSame([$day], array_keys($view['days']));

        $view = $this->get(route('pos.sales_report', ['month' => '2020-01']))->assertOk()->assertSee('No sales in these days.')->viewData('report');
        $this->assertSame(0, $view['total']['bills']);
        $this->get(route('pos.sales_report', ['month' => 'bad']))->assertSessionHasErrors('month');
    }

    public function test_a_backup_server_reports_the_bills_it_received(): void
    {
        $this->setting('backup.mode', 'BACKUP');
        $src = BackupSource::create(['server_id' => 'main-1', 'name' => 'Sufra Food Ltd', 'main_bills' => 3, 'main_total' => 900, 'last_at' => now()]);
        $sale = fn (int $id, string $status, float $total, array $pay) => BackupSale::create(['backup_source_id' => $src->id, 'remote_id' => $id, 'number' => 'POS-'.$id,
            'status' => $status, 'branch' => 'Sufra Gulshan', 'total' => $total, 'sold_at' => now(), 'data' => ['payments' => $pay]]);
        $sale(1, 'PAID', 500, [['method' => 'Cash', 'amount' => 300], ['method' => 'bKash', 'amount' => 200]]);
        $sale(2, 'PAID', 400, [['method' => 'Card', 'amount' => 400]]);
        $sale(3, 'VOID', 999, []);

        $view = $this->actingAs($this->u('SA-0001'))->get(route('pos.sales_report'))->assertOk()->assertSee('Received from the main server')->viewData('report');
        $this->assertSame(2, $view['total']['bills']);
        $this->assertEqualsWithDelta(900, $view['total']['total'], 0.01);
        $this->assertSame(['Cash' => 300.0, 'Card' => 400.0, 'bKash' => 200.0], array_map('floatval', array_replace(array_flip($view['methods']), $view['total']['pay'])));
        $this->assertSame(1, $view['cancelled']);

        $own = $this->get(route('pos.sales_report', ['source' => 'own']))->assertOk()->viewData('report');
        $this->assertSame($this->expected()['bills'], $own['total']['bills']);

        // a branch manager on the backup server sees the received bills of the own branch only
        $view = $this->actingAs($this->u('E-2001'))->get(route('pos.sales_report'))->assertOk()->viewData('report');
        $this->assertSame(2, $view['total']['bills']);
    }
}
