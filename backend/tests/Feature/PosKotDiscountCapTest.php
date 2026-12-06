<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\PosOrder;
use App\Services\MemberService;

/** POS: printed kitchen tickets (new items only for a running table) and the company discount / commission limits. */
class PosKotDiscountCapTest extends GroupOpsTestCase
{
    protected function lines(): array
    {
        $firni = Item::where('code', 'MN-010')->firstOrFail();   // ৳90
        $biryani = Item::where('code', 'MN-001')->firstOrFail(); // ৳320

        return [['item_id' => $firni->id, 'qty' => 2], ['item_id' => $biryani->id, 'qty' => 1]]; // ৳500
    }

    public function test_app_version_tells_the_app_when_a_new_build_is_online(): void
    {
        config(['groupops.app_release' => ['version' => '9.9.9', 'build' => 99, 'bytes' => 0, 'notes' => 'x']]);
        $this->getJson('/api/app-version')->assertOk()->assertJsonPath('version', '9.9.9')->assertJsonPath('build', 99)
            ->assertJsonPath('url', fn ($u) => str_ends_with($u, '/download/app'));
        // the file online is not the size of the new build yet → not offered
        config(['groupops.app_release.bytes' => 123]);
        $this->getJson('/api/app-version')->assertJsonPath('ready', false);
    }

    public function test_cashier_prints_kot_and_a_running_table_prints_only_new_items(): void
    {
        $cashier = $this->u('E-2011');
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 500]);
        $this->get(route('pos'))->assertOk()->assertSee('Send KOT')->assertSee('Add items → KOT', false)->assertSee('🖨 KOT', false)->assertSee('"kot_print":true', false);
        $j = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'lines' => $this->lines()])->assertOk()->json('order');
        $o = PosOrder::findOrFail($j['id']);

        $this->get(route('pos.kot.ticket', $o))->assertOk()->assertSee('KOT')->assertSee('Firni')->assertSee('Biryani')->assertSee('window.print', false)->assertDontSee('ADDED ITEMS');
        // nothing new → no second ticket
        $this->get(route('pos.kot.ticket', $o))->assertOk()->assertSee('Nothing new for the kitchen')->assertDontSee('window.print', false);
        // more food for the running bill: only that goes on the next ticket
        $lassi = Item::where('type', 'MENU')->whereNotIn('code', ['MN-010', 'MN-001'])->firstOrFail();
        $this->postJson(route('pos.update', $o), ['lines' => array_merge($this->lines(), [['item_id' => $lassi->id, 'qty' => 1]])])->assertOk();
        $this->assertSame('NEW', $o->lines()->where('item_id', $lassi->id)->value('kot_status'));
        $this->get(route('pos.kot.ticket', $o))->assertOk()->assertSee($lassi->name)->assertSee('ADDED ITEMS')->assertDontSee('Biryani');
        // reprint: everything
        $this->get(route('pos.kot.ticket', ['order' => $o, 'all' => 1]))->assertOk()->assertSee('REPRINT')->assertSee('Biryani')->assertSee($lassi->name);
        // another branch cannot
        $this->actingAs($this->u('E-3001'))->get(route('pos.kot.ticket', $o))->assertStatus(403);
    }

    public function test_discount_never_goes_above_the_company_limit(): void
    {
        $sa = $this->u('SA-0001');
        $this->setting('pos.max_total_discount_percent', 20);
        // rates above the member caps are refused
        $this->setting('members.max_discount_percent', 15);
        $this->setting('members.max_commission_percent', 10);
        $this->actingAs($sa)->post(route('members.store'), ['name' => 'Cap Owner', 'mobile' => '01799000077', 'type' => 'OWNER'])->assertSessionHas('ok');
        $this->post(route('members.rules.save'), ['r' => ['OWNER' => ['SELF' => ['_all' => ['d' => 25, 'c' => 5]]]]])->assertSessionHas('error');
        $this->post(route('members.rules.save'), ['r' => ['OWNER' => ['SELF' => ['_all' => ['d' => 5, 'c' => 12]]]]])->assertSessionHas('error');
        $this->assertSame(0, \App\Models\CommissionRule::count());
        $this->post(route('members.rules.save'), ['r' => ['OWNER' => ['SELF' => ['_all' => ['d' => 15, 'c' => 10]]]]])->assertSessionHas('ok');
        $this->get(route('members.rules'))->assertOk()->assertSee('Company limits');
        // a rate stored before the limit was lowered is cut down to the limit
        \App\Models\CommissionRule::query()->update(['discount_percent' => 40, 'percent' => 30]);
        MemberService::flush();
        $this->setting('members.max_discount_percent', 15);
        $this->assertEquals(15.0, MemberService::discountFor('OWNER', null, 'SELF'));
        $this->assertEquals(10.0, MemberService::percentFor('OWNER', null, 'SELF'));

        // a cashier with an own limit of 15 % + member 15 % = 30 % > company 20 %: refused
        $bm = $this->u('E-2011');
        $bm->update(['discount_limit' => 15]);
        $this->actingAs($bm->fresh())->post(route('pos.open'), ['opening_cash' => 500]);
        $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'referral' => '01799000077', 'referral_mode' => 'SELF', 'discount' => 75, 'lines' => $this->lines()])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'company limit'));
        // 25 + member 75 = 100 = 20 % of 500: allowed
        $j = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'referral' => '01799000077', 'referral_mode' => 'SELF', 'discount' => 25, 'lines' => $this->lines()])->assertOk()->json('order');
        $o = PosOrder::findOrFail($j['id']);
        $this->assertEquals(75, $o->member_discount);
        $this->assertEquals(100, $o->discount);
        // changing the bill later cannot push it over either
        $this->postJson(route('pos.update', $o), ['referral' => '01799000077', 'referral_mode' => 'SELF', 'discount' => 30, 'lines' => $this->lines()])->assertStatus(422);
        $this->assertEquals(100, $o->fresh()->discount);

        // a Taka limit on top: at most ৳60 a bill — the member discount alone is cut to ৳60, no cashier discount left
        $this->setting('pos.max_discount_amount', 60);
        $j = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'referral' => '01799000077', 'referral_mode' => 'SELF', 'lines' => $this->lines()])->assertOk()->json('order');
        $this->assertEquals(60, PosOrder::find($j['id'])->member_discount);
        $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'referral' => '01799000077', 'referral_mode' => 'SELF', 'discount' => 5, 'lines' => $this->lines()])->assertStatus(422);
        // nobody is above it — not even the Super Admin
        $this->setting('pos.max_discount_amount', 0);
        $this->actingAs($sa)->post(route('pos.open'), ['opening_cash' => 0, 'location_id' => $bm->location_id]);
        $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'discount' => 101, 'lines' => $this->lines()])->assertStatus(422);
        $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'discount' => 100, 'lines' => $this->lines()])->assertOk();
        // the POS screen gets the limits for its own check
        $this->get(route('pos'))->assertOk()->assertSee('"max_pct":20', false)->assertSee('I checked the member card');
    }
}
