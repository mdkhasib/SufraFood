<?php

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Item;
use App\Models\JournalEntry;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\PosOrderLine;
use App\Models\StockMovement;
use App\Services\ModulePlan;
use App\Support\Features;

/** Start-up plan (POS first, then stock, manufacturing, accounting), the Reports menu and the printed table QR card. */
class ModulesAndReportsTest extends GroupOpsTestCase
{
    private function sell(): PosOrder
    {
        $this->actingAs($this->u('E-2011'));
        $this->post(route('pos.open'), ['opening_cash' => 1000]);
        $o = $this->postJson(route('pos.store'), ['order_type' => 'DINE_IN', 'lines' => [['item_id' => Item::where('code', 'MN-001')->value('id'), 'qty' => 2]]])->json('order');
        $this->postJson(route('pos.pay', $o['id']), ['payments' => [['payment_method_id' => PaymentMethod::where('name', 'Cash')->value('id'), 'amount' => 2000]]])->assertOk();

        return PosOrder::find($o['id']);
    }

    /** everything paused except POS, as on the first day */
    private function onlyPos(): void
    {
        $sa = $this->u('SA-0001');
        foreach (['manufacturing', 'purchase', 'accounting', 'stock'] as $part) {
            ModulePlan::stop($part, $sa);
        }
        Features::flush();
    }

    public function test_pos_runs_alone_without_touching_stock_or_accounts(): void
    {
        $this->onlyPos();
        $this->assertTrue(ModulePlan::started('pos'));
        $this->assertFalse(ModulePlan::started('stock'));

        $moves = StockMovement::count();
        $journals = JournalEntry::count();
        $o = $this->sell();

        $this->assertSame('PAID', $o->status);
        $this->assertSame($moves, StockMovement::count(), 'no stock moves while stock is not started');
        $this->assertSame($journals, JournalEntry::count(), 'no journal while accounting is not started');
    }

    public function test_parts_start_in_order_and_link_from_their_start_day(): void
    {
        $this->onlyPos();
        $sa = $this->u('SA-0001');
        $this->actingAs($sa)->get(route('super.plan'))->assertOk()->assertSee('Start-up plan')->assertSee('Manufacturing (central kitchen)')->assertSee('Start first');

        // manufacturing needs stock
        $this->post(route('super.plan.start', 'manufacturing'))->assertSessionHas('error');
        $this->assertFalse(ModulePlan::started('manufacturing'));

        $this->post(route('super.plan.start', 'stock'))->assertSessionHas('ok');
        $this->post(route('super.plan.start', 'manufacturing'))->assertSessionHas('ok');
        Features::flush();
        $this->assertTrue(ModulePlan::started('manufacturing'));
        $this->assertTrue(Features::enabled('pos.recipe_deduction', null, true));
        $this->assertSame(today()->toDateString(), ModulePlan::startedOn('manufacturing')->toDateString());

        // stock cannot pause while manufacturing needs it
        $this->post(route('super.plan.stop', 'stock'))->assertSessionHas('error');

        // now a sale takes the recipe's ingredients out of the branch stock
        $moves = StockMovement::where('type', 'SALE')->count();
        $this->sell();
        $this->assertGreaterThan($moves, StockMovement::where('type', 'SALE')->count());

        // accounting from its start day, with opening balances
        $this->actingAs($sa)->post(route('super.plan.start', 'accounting'))->assertSessionHas('ok');
        Features::flush();
        $ma = MoneyAccount::where('active', true)->first();
        $this->post(route('super.plan.opening'), ['date' => today()->toDateString(), 'amounts' => [$ma->id => 5000], 'stock' => 1])->assertSessionHas('ok');
        $e = JournalEntry::latest('id')->first();
        $this->assertSame('Opening balances', $e->memo);
        $this->assertNotNull(ModulePlan::openingEntry());
        $this->assertEqualsWithDelta(5000 + ModulePlan::stockValue(), (float) $e->lines()->sum('credit'), 0.01);
        $this->post(route('super.plan.opening'), ['date' => today()->toDateString(), 'amounts' => []])->assertSessionHas('error');

        $journals = JournalEntry::count();
        $this->sell();
        $this->assertSame($journals + 1, JournalEntry::count(), 'the sale is posted to the books');
    }

    public function test_only_the_super_admin_runs_the_plan(): void
    {
        $this->actingAs($this->u('E-2001'))->get(route('super.plan'))->assertForbidden();
        $this->post(route('super.plan.start', 'pos'))->assertForbidden();
    }

    public function test_reports_menu_lists_what_each_person_may_open(): void
    {
        $this->actingAs($this->u('SA-0001'))->get(route('reports.index'))->assertOk()
            ->assertSee('Branch sales report')->assertSee('Product sales')->assertSee('Stock summary')->assertSee('Profit &amp; loss', false);

        $this->onlyPos();
        $this->get(route('reports.index'))->assertOk()->assertSee('Starts when this part is started');

        $this->actingAs($this->u('E-2011'))->get(route('reports.products'))->assertForbidden();
    }

    public function test_product_sales_add_up_to_the_bill_lines(): void
    {
        $o = $this->sell();
        $view = $this->actingAs($this->u('SA-0001'))->get(route('reports.products'))->assertOk()->viewData('report');
        $lines = PosOrderLine::whereHas('order', fn ($q) => $q->where('status', 'PAID')->whereRaw('coalesce(paid_at, created_at) between ? and ?', [now()->startOfMonth(), now()->endOfMonth()]))->get();
        $this->assertEqualsWithDelta((float) $lines->sum('total'), $view['amount'], 0.01);
        $this->assertEqualsWithDelta(array_sum(array_column($view['rows'], 'amount')), $view['amount'], 0.01);
        $this->assertArrayHasKey($o->lines()->first()->item->name, $view['rows']);

        foreach (['category', 'cashier', 'hour', 'type'] as $g) {
            $by = $this->get(route('reports.products', ['group' => $g]))->assertOk()->viewData('report');
            $this->assertEqualsWithDelta($view['amount'], $by['amount'], 0.01, $g);
        }
        // a branch manager sees the own branch only
        $mine = $this->actingAs($this->u('E-2001'))->get(route('reports.products'))->assertOk()->viewData('report');
        $this->assertLessThanOrEqual($view['bills'], $mine['bills']);
    }

    public function test_stock_summary_closing_equals_the_stock_ledger(): void
    {
        $this->sell();
        $loc = Location::where('code', 'BR-GUL')->first();
        $view = $this->actingAs($this->u('SA-0001'))->get(route('reports.stock', ['location' => $loc->id]))->assertOk()->viewData('report');
        $this->assertNotEmpty($view['rows']);
        foreach ($view['rows'] as $r) {
            $item = Item::where('name', $r['item'])->first();
            $ledger = (float) StockMovement::where('location_id', $loc->id)->where('item_id', $item->id)->where('created_at', '<=', now()->endOfMonth())->sum('qty');
            $this->assertEqualsWithDelta($ledger, $r['closing'], 0.001, $r['item']);
            $this->assertEqualsWithDelta($r['closing'], $r['opening'] + $r['received'] + $r['produced'] - $r['used'] - $r['wasted'] - $r['sent'] + $r['adjusted'], 0.001, $r['item']);
        }
    }

    public function test_printed_table_card_says_what_the_customer_can_do(): void
    {
        $table = DiningTable::whereHas('location', fn ($q) => $q->where('code', 'BR-GUL'))->first();
        $this->actingAs($this->u('SA-0001'))->get(route('qr.codes', ['location' => $table->location_id]))->assertOk()
            ->assertSee('TABLE '.$table->name)->assertSee('Order by yourself')->assertSee('নিজেই অর্ডার করুন')
            ->assertSee('Call the waiter')->assertSee('ওয়েটার ডাকুন')->assertSee('Ask for the bill')->assertSee('/t/'.$table->qr_token);

        // the header carries the branch's own brand name and logo
        $brand = $table->location->brand;
        if ($brand) {
            $this->get(route('qr.codes', ['location' => $table->location_id]))->assertSee($brand->name)->assertSee((string) $brand->logoUrl(), false);
        }

        $this->setting('qr.allow_order', 0);
        $this->get(route('qr.codes', ['location' => $table->location_id]))->assertOk()->assertDontSee('Order by yourself')->assertSee('Call the waiter');
    }
}
