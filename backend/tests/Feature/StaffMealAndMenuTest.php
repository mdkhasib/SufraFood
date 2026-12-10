<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\JournalLine;
use App\Models\PosOrder;
use App\Models\Stock;
use App\Models\User;
use App\Services\PosService;
use App\Services\StaffMealService;
use App\Support\KacchiMenu;

/** Staff meals (kitchen + stock, not a sale, daily allowance) and the printed menu with recipes and stock. */
class StaffMealAndMenuTest extends GroupOpsTestCase
{
    private function dish(string $code): Item
    {
        return Item::where('code', $code)->firstOrFail();
    }

    private function stock(int $loc, string $rawCode): float
    {
        return (float) Stock::where('location_id', $loc)->where('item_id', Item::where('code', $rawCode)->value('id'))->value('qty');
    }

    private function openCounter(): User
    {
        KacchiMenu::load();
        $cashier = $this->u('E-2011');
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 500]);

        return $cashier;
    }

    public function test_the_printed_menu_loads_once_with_recipes_and_stock(): void
    {
        $added = KacchiMenu::load();
        $this->assertSame(count(KacchiMenu::menu()), $added['dishes']);
        $this->assertGreaterThan(0, $added['stock']);
        $again = KacchiMenu::load();
        $this->assertSame(['raw' => 0, 'dishes' => 0, 'stock' => 0], $again);

        // every dish has a price, a recipe with raw materials and a food cost below its price
        foreach (array_keys(KacchiMenu::menu()) as $code) {
            $d = Item::with('recipe.lines.item')->where('code', $code)->firstOrFail();
            $this->assertGreaterThan(0, $d->sale_price, $code);
            $this->assertNotEmpty($d->recipe->lines->all(), $code);
            $this->assertGreaterThan(0, $d->last_price, $code);
            $this->assertLessThan($d->sale_price, $d->last_price, $d->name.' costs more than it sells for');
        }
        $this->assertSame(330.0, $this->dish('KK-604')->sale_price);
        $this->assertSame(10, KacchiMenu::retireOldDemoDishes());
    }

    public function test_a_sale_takes_the_recipe_out_of_the_branch_stock(): void
    {
        $cashier = $this->openCounter();
        $loc = $cashier->location_id;
        $mutton = $this->stock($loc, 'RM-011');
        $rice = $this->stock($loc, 'RM-101');

        $j = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'lines' => [['item_id' => $this->dish('KK-604')->id, 'qty' => 2]]])->assertOk()->json('order');
        $o = PosOrder::findOrFail($j['id']);
        PosService::pay($o, $cashier, [['payment_method_id' => \App\Models\PaymentMethod::where('type', 'CASH')->value('id'), 'amount' => $o->total]]);

        $this->assertEqualsWithDelta($mutton - 0.36, $this->stock($loc, 'RM-011'), 0.001);
        $this->assertEqualsWithDelta($rice - 0.36, $this->stock($loc, 'RM-101'), 0.001);
    }

    public function test_a_staff_meal_goes_to_the_kitchen_and_stock_but_is_not_a_sale(): void
    {
        $cashier = $this->openCounter();
        $loc = $cashier->location_id;
        $eater = User::where('location_id', $loc)->where('status', 'ACTIVE')->where('id', '!=', $cashier->id)->orderBy('id')->firstOrFail();
        $before = PosService::daySummary($loc, today());
        $flour = $this->stock($loc, 'RM-104');
        $this->get(route('pos'))->assertOk()->assertSee('STAFF MEAL')->assertSee('Waiter orders')->assertSee('Kitchen orders')
            ->assertSee('_server:null', false); // undeclared, the screen could not show "Send KOT" on a new order

        // breakfast ৳20 × 2 paratha
        $j = $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$eater->id], 'lines' => [['item_id' => $this->dish('KK-201')->id, 'qty' => 2]]])->assertOk()->json();
        $this->assertEquals(40, $j['used'][$eater->id]);
        $o = PosOrder::findOrFail($j['order']['id']);
        $this->assertSame('STAFF', $o->status);
        $this->assertEquals(0, $o->vat);
        $this->assertEqualsWithDelta($flour - 0.14, $this->stock($loc, 'RM-104'), 0.001);
        $this->assertGreaterThan(0, JournalLine::whereHas('account', fn ($q) => $q->where('code', '6620'))->sum('debit'));

        // not a sale
        $after = PosService::daySummary($loc, today());
        $this->assertEquals($before['total'], $after['total']);
        $this->assertEquals($before['orders'], $after['orders']);
        $this->assertEquals(40, $after['staff_value']);

        // the kitchen sees it
        $this->get(route('pos.kot.ticket', $o))->assertOk()->assertSee('STAFF MEAL')->assertSee('Paratha');
        $this->actingAs($this->u('E-2001'));
        $feed = $this->getJson(route('pos.kds.feed'))->assertOk()->json();
        $this->assertSame($eater->name, collect($feed)->firstWhere('id', $o->id)['staff']);

        // lunch + dinner count together: ৳180 more is exactly the ৳220, then nothing is left
        $this->actingAs($cashier);
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$eater->id], 'lines' => [['item_id' => $this->dish('KK-503')->id, 'qty' => 1]]])->assertOk();
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$eater->id], 'lines' => [['item_id' => $this->dish('KK-804')->id, 'qty' => 1]]])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'food allowance'));
        $day = StaffMealService::today($eater->fresh());
        $this->assertEquals([220.0, 220.0, 0.0], [$day['allowance'], $day['used'], $day['left']]);
        $this->assertCount(2, $day['meals']);

        // the staff member sees it beside the wallet (web and app)
        $this->actingAs($eater)->get(route('wallet'))->assertOk()->assertSee('food allowance');
        \Laravel\Sanctum\Sanctum::actingAs($eater);
        $this->getJson('/api/my-wallet')->assertOk()->assertJsonPath('meal.used', fn ($v) => (float) $v === 220.0);

        // a manager cancels a wrong entry: stock and allowance come back
        $this->actingAs($this->u('E-2001'), 'web')->post(route('pos.void', $o), ['reason' => 'wrong person'])->assertSessionHas('ok');
        $this->assertSame('VOID', $o->fresh()->status);
        $this->assertEqualsWithDelta($flour, $this->stock($loc, 'RM-104'), 0.001);
        $this->assertEquals(40, StaffMealService::today($eater->fresh())['left']);

        // a new day starts fresh, nothing carried forward
        $this->travel(1)->days();
        $day = StaffMealService::today($eater->fresh());
        $this->assertEquals([220.0, 0.0, 220.0], [$day['allowance'], $day['used'], $day['left']]);
    }

    public function test_the_allowance_is_set_role_by_role_by_the_super_admin(): void
    {
        $cashier = $this->openCounter();
        $this->get(route('setup.staff_meals'))->assertStatus(403);
        $this->actingAs($this->u('SA-0001'))->get(route('setup.staff_meals'))->assertOk()->assertSee('Cashier');
        $this->post(route('setup.staff_meals.save'), ['default' => 220, 'role' => [$cashier->role_id => 50]])->assertSessionHas('ok');
        \App\Support\Features::flush();
        $this->assertEquals(50, StaffMealService::allowance($cashier->fresh()));

        $this->actingAs($cashier->fresh());
        $this->postJson(route('pos.staff_meal'), ['staff_id' => $cashier->id, 'lines' => [['item_id' => $this->dish('KK-804')->id, 'qty' => 3]]])->assertStatus(422);
        $this->postJson(route('pos.staff_meal'), ['staff_id' => $cashier->id, 'lines' => [['item_id' => $this->dish('KK-804')->id, 'qty' => 2]]])->assertOk();
        // somebody from another branch cannot be billed here
        $other = User::where('location_id', '!=', $cashier->location_id)->whereNotNull('location_id')->where('status', 'ACTIVE')->firstOrFail();
        $this->postJson(route('pos.staff_meal'), ['staff_id' => $other->id, 'lines' => [['item_id' => $this->dish('KK-804')->id, 'qty' => 1]]])->assertStatus(422);
    }

    public function test_the_pos_still_gets_waiter_orders_when_qr_ordering_is_off(): void
    {
        $this->openCounter();
        $this->setting('qr.enabled', 0);
        $this->getJson(route('calls.feed'))->assertOk();
    }
}
