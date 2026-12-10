<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\PosService;
use App\Services\StaffMealService;
use App\Support\KacchiMenu;

/** Every dish of the printed menu, and staff sharing one meal from their food allowances. */
class PrintedMenuAndSharedMealTest extends GroupOpsTestCase
{
    /** typed from the printed menu card: Bangla name => price */
    private const CARD = [
        // সকালের নাস্তা
        'নেহারি' => 180, 'চিকেন সুপ' => 160, 'চনার ডাল' => 30, 'আলু ভাজি' => 30, 'সবজি ভাজি' => 30, 'মুরগি লটপটি' => 100, 'ডাল খাশি' => 180, 'ডিম ভাজি / পোচ' => 20, 'হালুয়া' => 30,
        // পরোটা / রুটি / নান
        'পরোটা' => 20, 'তন্দুর রুটি' => 20, 'সিদ্ধ রুটি' => 20, 'রেগুলার নান' => 30, 'বাটার নান' => 50, 'গারলিক নান' => 70,
        // অন্যান্য
        'মুরগির রোস্ট' => 150, 'চিকেন জালি কাবাব' => 60, 'আলু বুখারা চাটনি' => 20,
        // দুপুরের খাবার
        'সাদা ভাত' => 50, 'ডাল' => 20, 'লাল শাক' => 30, 'পালং শাক' => 30, 'পুঁই শাক' => 30, 'মিক্স সবজি' => 40,
        'আলু ভর্তা' => 30, 'টমেটো ভর্তা' => 30, 'শিম ভর্তা' => 30, 'শুঁটকি ভর্তা' => 30, 'মাছ ভর্তা' => 30, 'বেগুন ভর্তা' => 30,
        // গোশত
        'বিফ লাল ভুনা' => 280, 'বিফ কালা ভুনা' => 300, 'চিকেন ঝাল ফ্রাই' => 180,
        // কাচ্চি / বিরিয়ানি
        'চিনিগুড়া পোলাও' => 120, 'বিফ তেহারি হাফ' => 160, 'বিফ তেহারি ফুল' => 260, 'বাসমতি কাচ্চি' => 330, 'কাচ্চি খাদক' => 540,
        'বাসমতি কাচ্চি, বোরহানি, ফিরনি' => 460, 'বাসমতি কাচ্চি, বাদাম শরবত, জালি কাবাব' => 470, 'কাচ্চি, মুরগির রোস্ট, বোরহানি, জালি কাবাব' => 590,
        // কাবাব
        'চিকেন টেংরি কাবাব' => 380, 'চিকেন কাশ্মীরি বটি কাবাব' => 200, 'চিকেন হারিয়ালি কাবাব' => 200, 'চিকেন আফগানী তান্দুরি কাবাব' => 200,
        'চিকেন রেশমি কাবাব' => 200, 'চিকেন মালাই কাবাব' => 250, 'চিকেন চাপ মাসালা' => 170,
        'চিকেন গ্রিল কোয়ার্টার' => 130, 'চিকেন গ্রিল হাফ' => 250, 'চিকেন গ্রিল ফুল' => 500, 'বিফ শিক কাবাব' => 220,
        // মিষ্টান্ন ও পানীয়
        'জাফরানি বাদাম শরবত' => 90, 'বোরহানি' => 70, 'ফিরনি' => 70, 'চা' => 20,
    ];

    private function dish(string $code): Item
    {
        return Item::where('code', $code)->firstOrFail();
    }

    private function counter(): User
    {
        KacchiMenu::load();
        $cashier = $this->u('E-2011');
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 500]);

        return $cashier;
    }

    private function eaters(User $cashier, int $n)
    {
        return User::where('location_id', $cashier->location_id)->where('status', 'ACTIVE')->where('id', '!=', $cashier->id)->orderBy('id')->take($n)->get();
    }

    public function test_every_dish_on_the_card_sells_with_vat_and_uses_its_recipe(): void
    {
        $cashier = $this->counter();
        $dishes = Item::with('recipe.lines')->where('type', 'MENU')->where('code', 'like', 'KK-%')->get();
        // the card and the item list are the same dishes at the same prices
        $this->assertCount(count(self::CARD), $dishes);
        $byName = $dishes->keyBy(fn ($d) => str_replace('রোষ্ট', 'রোস্ট', $d->name_bn));
        $card = 0;
        foreach (self::CARD as $bn => $price) {
            $this->assertTrue($byName->has($bn), 'Missing from the item list: '.$bn);
            $this->assertEquals($price, $byName[$bn]->sale_price, $bn);
            $card += $price;
        }

        // one of everything on one bill
        $j = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'lines' => $dishes->map(fn ($d) => ['item_id' => $d->id, 'qty' => 1])->all()])->assertOk()->json('order');
        $o = PosOrder::findOrFail($j['id']);
        $this->assertEquals($card, $o->subtotal);
        $this->assertEquals(round($card * 0.05, 2), $o->vat);
        $this->assertEquals(round($card * 1.05, 2), $o->total);

        $need = [];
        foreach ($dishes as $d) {
            foreach ($d->recipe->lines as $l) {
                $need[$l->item_id] = ($need[$l->item_id] ?? 0) + $l->qty;
            }
        }
        $before = Stock::where('location_id', $cashier->location_id)->pluck('qty', 'item_id');
        PosService::pay($o, $cashier, [['payment_method_id' => PaymentMethod::where('type', 'CASH')->value('id'), 'amount' => $o->total]]);
        foreach ($need as $itemId => $qty) {
            $after = (float) Stock::where('location_id', $cashier->location_id)->where('item_id', $itemId)->value('qty');
            $this->assertEqualsWithDelta((float) $before[$itemId] - $qty, $after, 0.002, Item::find($itemId)->name);
            $this->assertGreaterThanOrEqual(0, $after, 'Sample stock is too small for '.Item::find($itemId)->name);
        }
    }

    public function test_three_staff_share_one_kacchi_equally(): void
    {
        $cashier = $this->counter();
        [$a, $b, $c] = $this->eaters($cashier, 3)->all();
        $kacchi = $this->dish('KK-604');
        $mutton = fn () => (float) Stock::where('location_id', $cashier->location_id)->where('item_id', $this->dish('RM-011')->id)->value('qty');
        $stock = $mutton();
        $line = [['item_id' => $kacchi->id, 'qty' => 1]];

        // one person cannot afford ৳330
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$a->id], 'lines' => $line])->assertStatus(422);
        // three can: ৳110 each (a name sent twice counts once)
        $j = $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$a->id, $b->id, $c->id, $a->id], 'lines' => $line])->assertOk()->json();
        $o = PosOrder::findOrFail($j['order']['id']);
        $this->assertEquals([110.0, 110.0, 110.0], $o->mealShares()->orderBy('id')->pluck('amount')->all());
        foreach ([$a, $b, $c] as $p) {
            $this->assertEquals(110.0, StaffMealService::used($p->id));
            $this->assertEquals(110, $j['used'][$p->id]);
        }
        // one plate of food leaves the stock, not three
        $this->assertEqualsWithDelta($stock - 0.18, $mutton(), 0.001);
        $this->assertSame(1, StockMovement::where('ref_type', 'PosOrder')->where('ref_id', $o->id)->where('item_id', $this->dish('RM-011')->id)->count());
        $this->assertEquals(330, PosService::daySummary($cashier->location_id, today())['staff_value']);

        $day = StaffMealService::today($a->fresh());
        $this->assertEquals(110.0, $day['left']);
        $this->assertStringContainsString('shared with '.$b->name, $day['meals'][0]['items']);
        $this->get(route('pos.kot.ticket', $o))->assertOk()->assertSee($a->name)->assertSee($c->name);
        $this->actingAs($this->u('E-2001'));
        $this->assertStringContainsString($b->name, collect($this->getJson(route('pos.kds.feed'))->json())->firstWhere('id', $o->id)['staff']);
        $this->get(route('pos.orders'))->assertOk()->assertSee($b->name.' ৳110');

        // cancelling gives all three their allowance back
        $this->post(route('pos.void', $o), ['reason' => 'not taken'])->assertSessionHas('ok');
        foreach ([$a, $b, $c] as $p) {
            $this->assertEquals(0.0, StaffMealService::used($p->id));
        }
        $this->assertEqualsWithDelta($stock, $mutton(), 0.001);
    }

    public function test_a_shared_meal_is_refused_when_one_person_has_too_little_left(): void
    {
        $cashier = $this->counter();
        [$a, $b, $c] = $this->eaters($cashier, 3)->all();
        // a has eaten ৳180 already, ৳40 is left
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$a->id], 'lines' => [['item_id' => $this->dish('KK-503')->id, 'qty' => 1]]])->assertOk();
        $line = [['item_id' => $this->dish('KK-604')->id, 'qty' => 1]];
        $count = PosOrder::count();
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$a->id, $b->id, $c->id], 'lines' => $line])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, $a->name.' has ৳40 left') && ! str_contains($m, $b->name));
        $this->assertSame($count, PosOrder::count());
        $this->assertEquals(0.0, StaffMealService::used($b->id));
        // the other two can still share it
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$b->id, $c->id], 'lines' => $line])->assertOk();
        $this->assertEquals(165.0, StaffMealService::used($c->id));
        // somebody from another branch cannot join
        $other = User::where('location_id', '!=', $cashier->location_id)->whereNotNull('location_id')->where('status', 'ACTIVE')->firstOrFail();
        $this->postJson(route('pos.staff_meal'), ['staff_ids' => [$b->id, $other->id], 'lines' => [['item_id' => $this->dish('KK-804')->id, 'qty' => 1]]])->assertStatus(422);
    }

    public function test_an_amount_that_does_not_divide_is_split_to_the_paisa(): void
    {
        $this->assertEquals([33.34, 33.33, 33.33], StaffMealService::split(100, 3));
        $this->assertEquals([180.0, 180.0, 180.0], StaffMealService::split(540, 3));
        $this->assertEquals(100.0, round(array_sum(StaffMealService::split(100, 7)), 2));
    }
}
