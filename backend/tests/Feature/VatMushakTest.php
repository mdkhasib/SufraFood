<?php

namespace Tests\Feature;

use App\Models\Item;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\User;
use App\Services\VatMushak;
use App\Support\Brand;

/** Bangladesh VAT: the Mushak-6.3 tax invoice on POS bills, buyer details and the VAT sales register. */
class VatMushakTest extends GroupOpsTestCase
{
    /** a paid bill: 3 × MN-001 + 1 × MN-002, with a small cashier discount */
    private function sell(float $discount = 0, bool $pay = true): PosOrder
    {
        $this->actingAs($this->u('E-2011'));
        $this->post(route('pos.open'), ['opening_cash' => 1000]);
        $o = $this->postJson(route('pos.store'), ['order_type' => 'DINE_IN', 'discount' => $discount, 'lines' => [
            ['item_id' => Item::where('code', 'MN-001')->value('id'), 'qty' => 3],
            ['item_id' => Item::where('code', 'MN-002')->value('id'), 'qty' => 1],
        ]])->assertOk()->json('order');
        if ($pay) {
            $this->postJson(route('pos.pay', $o['id']), ['payments' => [['payment_method_id' => PaymentMethod::where('name', 'Cash')->value('id'), 'amount' => 5000]]])->assertOk();
        }

        return PosOrder::find($o['id']);
    }

    public function test_a_paid_bill_prints_as_the_mushak_tax_invoice_once_the_bin_is_entered(): void
    {
        $this->setting('company.vat_reg', '');
        $o = $this->sell();
        $this->get(route('pos.receipt', $o))->assertOk()->assertDontSee('মূসক-৬.৩')
            ->assertSee(Brand::branchName($o->location))->assertSee('Sufra Food Ltd'); // the branch's brand on top, the company below

        $this->setting('company.vat_reg', '000123456-0101');
        $this->get(route('pos.receipt', $o))->assertOk()->assertSee('মূসক-৬.৩')->assertSee('কর চালানপত্র')->assertSee('000123456-0101')
            ->assertSee($o->number)->assertSee(number_format(VatMushak::taxable($o), 2))->assertSee(number_format($o->vat, 2))->assertSee('স্বাক্ষর');

        // an unpaid bill is not a tax invoice; the switch turns it off
        $open = $this->sell(0, false);
        $this->get(route('pos.receipt', $open))->assertOk()->assertDontSee('মূসক-৬.৩');
        $this->setting('vat.mushak_bill', 0);
        $this->get(route('pos.receipt', $o))->assertOk()->assertDontSee('মূসক-৬.৩');
    }

    public function test_line_values_and_vat_add_up_to_the_bill_with_discount_and_service_charge(): void
    {
        $this->setting('company.vat_reg', '000123456-0101');
        $this->setting('pos.service_charge_percent', 10);
        $o = $this->sell(7);
        $this->assertGreaterThan(0, (float) $o->service_charge);
        $this->assertEqualsWithDelta((float) $o->subtotal - 7 + (float) $o->service_charge, VatMushak::taxable($o), 0.001);
        $this->assertEquals(5.0, VatMushak::rate($o));

        $lines = VatMushak::lines($o);
        $this->assertCount(2, $lines);
        $this->assertEqualsWithDelta(VatMushak::taxable($o), array_sum(array_column($lines, 'value')), 0.001);
        $this->assertEqualsWithDelta((float) $o->vat, array_sum(array_column($lines, 'vat')), 0.001);
        $this->assertEqualsWithDelta((float) $o->total, array_sum(array_column($lines, 'total')), 0.001);

        // the A5 page shows the full Mushak-6.3 table
        $this->setting('receipt.paper', 'A5');
        $this->get(route('pos.receipt', $o))->assertOk()->assertSee('পণ্য বা সেবার বর্ণনা')->assertSee('সকল শুল্ক ও করসহ মূল্য')->assertSee(number_format($o->total, 2));
    }

    public function test_a_company_buyer_name_and_bin_go_on_the_invoice(): void
    {
        $this->setting('company.vat_reg', '000123456-0101');
        $o = $this->sell();
        $this->post(route('pos.buyer', $o), ['buyer_name' => 'ACME Ltd', 'buyer_bin' => 'abc'])->assertSessionHasErrors('buyer_bin');
        $this->post(route('pos.buyer', $o), ['buyer_name' => 'ACME Ltd', 'buyer_bin' => '000987654-0202', 'buyer_address' => 'Banani, Dhaka'])->assertRedirect(route('pos.receipt', $o));
        $this->get(route('pos.receipt', $o))->assertSee('ACME Ltd')->assertSee('000987654-0202')->assertSee('Banani, Dhaka');

        // a cashier of another branch may not touch it
        $other = User::whereHas('role', fn ($q) => $q->where('key', 'cashier'))->where('location_id', '!=', $o->location_id)->first();
        if ($other) {
            $this->actingAs($other)->post(route('pos.buyer', $o), ['buyer_name' => 'X'])->assertForbidden();
        }
    }

    public function test_vat_register_adds_up_the_paid_bills_of_the_month(): void
    {
        $this->setting('company.vat_reg', '000123456-0101');
        $o = $this->sell();
        $void = $this->sell(0, false);
        $void->update(['status' => 'VOID', 'void_reason' => 'test']);

        $R = $this->actingAs($this->u('SA-0001'))->get(route('reports.vat', ['view' => 'bills']))->assertOk()->assertSee($o->number)->viewData('report');
        $paid = PosOrder::where('status', 'PAID')->whereRaw('coalesce(paid_at, created_at) between ? and ?', [now()->startOfMonth(), now()->endOfMonth()])->get();
        $this->assertSame($paid->count(), $R['count']);
        $this->assertEqualsWithDelta((float) $paid->sum('vat'), $R['vat'], 0.01);
        $this->assertEqualsWithDelta((float) $paid->sum('total'), $R['total'], 0.01);
        $this->assertEqualsWithDelta($R['total'], $R['value'] + $R['vat'], 0.01);
        $this->assertEqualsWithDelta($R['vat'], array_sum(array_column($R['rates'], 'vat')), 0.01);
        $this->assertEqualsWithDelta($R['vat'], array_sum(array_column($R['days'], 'vat')), 0.01);
        $this->assertGreaterThanOrEqual(1, $R['voids']);
        $this->assertNotContains($void->number, array_column($R['bills'], 'number'));

        // a cashier without the report permission cannot open it
        $this->actingAs($this->u('E-2011'))->get(route('reports.vat'))->assertForbidden();
    }
}
