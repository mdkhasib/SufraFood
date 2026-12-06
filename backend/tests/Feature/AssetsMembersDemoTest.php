<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\JournalLine;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\User;
use App\Services\MemberService;
use App\Services\WalletService;
use App\Support\DemoDb;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** POS: waiter + table on new bills, changing open bills, referral commission; fixed assets; members import; demo database. */
class AssetsMembersDemoTest extends GroupOpsTestCase
{
    protected function cash(): int
    {
        return (int) PaymentMethod::where('name', 'Cash')->value('id');
    }

    protected function acc(string $code): float
    {
        $id = \App\Models\Account::where('code', $code)->value('id');

        return round((float) JournalLine::where('account_id', $id)->sum('debit') - (float) JournalLine::where('account_id', $id)->sum('credit'), 2);
    }

    public function test_cashier_new_bill_with_waiter_table_and_referral_pays_member_commission(): void
    {
        $sa = $this->u('SA-0001');
        $this->actingAs($sa)->post(route('members.store'), ['name' => 'Abdul Owner', 'mobile' => '01799000001', 'type' => 'OWNER'])->assertSessionHas('ok');
        $owner = User::where('phone', '01799000001')->firstOrFail();
        $this->assertSame('MEMBER', $owner->account_type);
        $this->assertStringStartsWith('M-', $owner->employee_code);
        // friends & family (GUEST): guests get 5 % off, the owner 5 % commission; desserts: no discount, 10 % commission
        // the owner eating (SELF): 10 % off, 3 % commission; desserts: 20 % off, no commission
        $this->post(route('members.rules.save'), ['r' => ['OWNER' => [
            'GUEST' => ['_all' => ['d' => 5, 'c' => 5], 'Dessert' => ['d' => 0, 'c' => 10], 'Rice' => ['d' => '', 'c' => '']],
            'SELF' => ['_all' => ['d' => 10, 'c' => 3], 'Dessert' => ['d' => 20, 'c' => '']],
        ]]])->assertSessionHas('ok');
        $this->assertEquals(10.0, MemberService::percentFor('OWNER', 'Dessert'));
        $this->assertEquals(5.0, MemberService::percentFor('OWNER', 'Rice'));
        $this->assertEquals(20.0, MemberService::discountFor('OWNER', 'Dessert', 'SELF'));
        $this->assertEquals(0.0, MemberService::percentFor('OWNER', 'Dessert', 'SELF'));
        $this->get(route('members.rules'))->assertOk()->assertSee('Friends &amp; family', false)->assertSee('name="r[OWNER][SELF][Dessert][d]" value="20"', false);

        $cashier = $this->u('E-2011');
        $karim = $this->u('E-2005');
        $t1 = DiningTable::where('location_id', $cashier->location_id)->where('name', 'T1')->firstOrFail();
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 500]);
        $this->get(route('pos'))->assertOk()->assertSee('waiter (optional)')->assertSee('referral mobile')->assertSee($karim->name)->assertSee('Full screen')->assertSee('Member himself');
        // the card's QR is just the mobile number (an older "SUFRA-REF:…" QR still works)
        $this->getJson(route('pos.referral', ['phone' => '01799000001']))->assertOk()->assertJsonPath('name', 'Abdul Owner')->assertJsonPath('member_type', 'OWNER');
        $this->getJson(route('pos.referral', ['phone' => 'SUFRA-REF:01799000001']))->assertOk();
        $this->getJson(route('pos.referral', ['phone' => '01799000999']))->assertNotFound();

        $firni = Item::where('code', 'MN-010')->firstOrFail();   // Dessert ৳90
        $biryani = Item::where('code', 'MN-001')->firstOrFail(); // Rice ৳320
        $lines = [['item_id' => $firni->id, 'qty' => 2], ['item_id' => $biryani->id, 'qty' => 1]]; // ৳180 + ৳320

        // 1) the owner's friends: the number only (friend / family is the default)
        $j = $this->postJson(route('pos.store'), ['order_type' => 'DINE_IN', 'dining_table_id' => $t1->id, 'waiter_id' => $karim->id, 'referral' => '+8801799000001', 'lines' => $lines])->assertOk()->json('order');
        $o = PosOrder::findOrFail($j['id']);
        $this->assertSame($karim->id, $o->waiter_id);
        $this->assertSame($owner->id, $o->referral_user_id);
        $this->assertSame('GUEST', $o->referral_mode);
        $this->assertSame($t1->id, $o->dining_table_id);
        $this->assertEquals(16, $o->member_discount); // biryani 320 × 5 %, firni 0 %
        $this->assertEquals(16, $o->discount);
        $this->assertEquals(round(484 * 1.05, 2), $o->total);
        // a waiter from another branch is refused
        $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'waiter_id' => $this->u('E-3001')->id, 'lines' => [['item_id' => $firni->id, 'qty' => 1]]])->assertStatus(422);
        $this->postJson(route('pos.pay', $o), ['payments' => [['payment_method_id' => $this->cash(), 'amount' => 1000]]])->assertOk();
        // commission after the discount (484 / 500): firni 180 × 0.968 × 10 % + biryani 320 × 0.968 × 5 % = 17.42 + 15.49
        $this->assertEquals(32.91, WalletService::balance($owner));
        $this->assertTrue($o->fresh()->commission_paid);
        $this->assertSame(0.0, MemberService::payCommission($o->fresh()));
        $this->get(route('pos.receipt', $o))->assertOk()->assertSee('Member guest discount')->assertSee('-16.00');

        // 2) the owner himself: category discounts for him (beyond the cashier's own 0 % limit), smaller commission
        $j = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'referral' => '01799000001', 'referral_mode' => 'SELF', 'lines' => $lines])->assertOk()->json('order');
        $o2 = PosOrder::findOrFail($j['id']);
        $this->assertEquals(68, $o2->member_discount); // firni 180 × 20 % + biryani 320 × 10 %
        // switching the bill to "friend / family" and back re-prices it
        $this->postJson(route('pos.update', $o2), ['referral' => '01799000001', 'referral_mode' => 'GUEST', 'lines' => $lines])->assertOk();
        $this->assertEquals(16, $o2->fresh()->member_discount);
        $this->postJson(route('pos.update', $o2), ['referral' => '01799000001', 'referral_mode' => 'SELF', 'lines' => $lines])->assertOk();
        $o2->refresh();
        $this->assertEquals(68, $o2->member_discount);
        $this->assertEquals(68, $o2->discount);
        $this->assertEquals(round(432 * 1.05, 2), $o2->total);
        $this->postJson(route('pos.pay', $o2), ['payments' => [['payment_method_id' => $this->cash(), 'amount' => 1000]]])->assertOk();
        // commission: desserts 0 %, biryani 320 × 0.864 × 3 % = 8.29
        $this->assertEquals(41.20, WalletService::balance($owner));
        $this->assertEquals(41.20, $this->acc('6610'));
        $this->get(route('pos.receipt', $o2))->assertSee('Member discount')->assertSee('-68.00');
        // the member signs in: only their wallet + referral sales
        auth()->logout();
        $this->post('/login', ['login' => '01799000001', 'password' => '000001'])->assertRedirect('/');
        $this->get('/')->assertRedirect(route('members.mine'));
        $this->get(route('members.mine'))->assertOk()->assertSee('My referral sales')->assertSee($o->number)->assertSee($o2->number)->assertSee('৳32.91')->assertSee('৳8.29')->assertSee('My guests')->assertDontSee('POS billing')->assertDontSee('My tasks');
        $this->get(route('members.index'))->assertForbidden();
    }

    public function test_cashier_changes_a_waiters_order_before_the_kot_and_switches_the_order_type(): void
    {
        $cashier = $this->u('E-2011');
        $karim = $this->u('E-2005');
        $t1 = DiningTable::where('location_id', $cashier->location_id)->where('name', 'T1')->firstOrFail();
        $t1->waiters()->sync([$karim->id]);
        $firni = Item::where('code', 'MN-010')->firstOrFail();
        $borhani = Item::where('code', 'MN-006')->firstOrFail();
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 500]);

        $this->api('E-2005');
        $num = $this->postJson('/api/waiter/orders', ['table_id' => $t1->id, 'lines' => [['item_id' => $firni->id, 'qty' => 2]]])->assertOk()->json('number');
        $o = PosOrder::where('number', $num)->firstOrFail();
        $this->assertFalse($o->kot_sent);

        // the cashier changes it (3 firni + 2 borhani) and sends the KOT in one go
        $this->actingAs($cashier)->postJson(route('pos.update', $o), ['order_type' => 'DINE_IN', 'dining_table_id' => $t1->id, 'waiter_id' => $karim->id, 'send_kot' => true,
            'lines' => [['item_id' => $firni->id, 'qty' => 3], ['item_id' => $borhani->id, 'qty' => 2]]])->assertOk()->assertJsonPath('order.kot_sent', true);
        $o->refresh();
        $this->assertEquals(3, $o->lines->where('item_id', $firni->id)->sum('qty'));
        $this->assertSame(['NEW'], $o->lines->pluck('kot_status')->unique()->values()->all());
        $this->assertEquals(round((3 * 90 + 2 * 80) * 1.05, 2), (float) $o->total);

        // more food for the running table goes straight to the kitchen
        $this->postJson(route('pos.update', $o), ['lines' => [['item_id' => $firni->id, 'qty' => 4], ['item_id' => $borhani->id, 'qty' => 2]]])->assertOk();
        $this->assertSame(2, $o->lines()->where('item_id', $firni->id)->count());
        $this->assertSame(0, $o->lines()->where('kot_status', 'HOLD')->count());
        // taking food off after the kitchen has it needs a manager (POS void)
        $this->postJson(route('pos.update', $o), ['lines' => [['item_id' => $firni->id, 'qty' => 1], ['item_id' => $borhani->id, 'qty' => 2]]])->assertStatus(422);
        $this->actingAs($this->u('SA-0001'))->postJson(route('pos.update', $o), ['lines' => [['item_id' => $firni->id, 'qty' => 1], ['item_id' => $borhani->id, 'qty' => 2]]])->assertOk();
        $this->assertEquals(1, (float) $o->lines()->where('item_id', $firni->id)->sum('qty'));
        $this->assertTrue(\App\Models\AuditLog::where('action', 'pos.reduce')->exists());

        // switch: takeaway (table cleared), then home delivery (needs phone + address)
        $this->actingAs($cashier)->postJson(route('pos.update', $o), ['order_type' => 'TAKEAWAY', 'lines' => [['item_id' => $firni->id, 'qty' => 1], ['item_id' => $borhani->id, 'qty' => 2]]])->assertOk();
        $this->assertNull($o->fresh()->dining_table_id);
        $this->postJson(route('pos.update', $o), ['order_type' => 'DELIVERY', 'lines' => [['item_id' => $firni->id, 'qty' => 1], ['item_id' => $borhani->id, 'qty' => 2]]])->assertStatus(422);
        $this->postJson(route('pos.update', $o), ['order_type' => 'DELIVERY', 'customer_phone' => '01811111111', 'delivery_address' => 'House 5, Road 2', 'lines' => [['item_id' => $firni->id, 'qty' => 1], ['item_id' => $borhani->id, 'qty' => 2]]])->assertOk();
        $this->assertSame('COOKING', $o->fresh()->delivery_status);
        $this->postJson(route('pos.update', $o), ['order_type' => 'TAKEAWAY', 'lines' => [['item_id' => $firni->id, 'qty' => 1], ['item_id' => $borhani->id, 'qty' => 2]]])->assertOk();
        $this->assertNull($o->fresh()->delivery_status);
    }

    public function test_table_waiters_page_follows_the_role_permission(): void
    {
        $this->actingAs($this->u('E-2001'))->get(route('tables.waiters'))->assertOk(); // branch manager
        $this->actingAs($this->u('E-2011'))->get(route('tables.waiters'))->assertForbidden(); // cashier
        $floor = User::whereHas('role', fn ($q) => $q->where('key', 'floor_manager'))->firstOrFail();
        $this->actingAs($floor)->get(route('tables.waiters'))->assertForbidden();
        // given in Roles & permissions → allowed
        DB::table('role_permissions')->insert(['role_id' => $floor->role_id, 'permission' => 'pos.table_waiters']);
        $this->actingAs($floor->fresh())->get(route('tables.waiters'))->assertOk();
    }

    public function test_fixed_assets_register_depreciate_move_dispose_and_barcode_labels(): void
    {
        $sa = $this->u('SA-0001');
        $gul = Location::where('code', 'BR-GUL')->firstOrFail();
        $ho = Location::where('code', 'HO')->firstOrFail();
        $cash = MoneyAccount::where('name', 'HO Main Cash')->firstOrFail();
        $bought = now()->subMonths(3)->startOfMonth();
        $this->actingAs($sa)->post(route('assets.store'), ['name' => 'Deep freezer 500L', 'category' => 'Refrigeration', 'location_id' => $gul->id, 'purchase_date' => $bought->toDateString(),
            'cost' => 120000, 'salvage_value' => 0, 'useful_life_months' => 60, 'method' => 'SL', 'pay' => (string) $cash->id])->assertSessionHas('ok');
        $a = Asset::where('name', 'Deep freezer 500L')->firstOrFail();
        $this->assertSame('AST-00001', $a->code);
        $this->assertTrue($a->posted);
        $this->assertEquals(120000, $this->acc('1500'));

        // depreciation up to last month: 3 months × 2,000; running it again changes nothing
        $last = now()->subMonth()->format('Y-m');
        $this->post(route('assets.depreciate'), ['period' => $last])->assertSessionHas('ok');
        $this->assertEquals(6000, $a->fresh()->accumulated);
        $this->post(route('assets.depreciate'), ['period' => $last]);
        $this->assertEquals(6000, $a->fresh()->accumulated);
        $this->assertSame(3, $a->depreciations()->count());
        $this->assertEquals(6000, $this->acc('6700'));
        $this->assertEquals(-6000, $this->acc('1590'));
        $this->post(route('assets.depreciate'), ['period' => now()->addMonth()->format('Y-m')])->assertSessionHas('error'); // future month

        // declining balance: 20 % a year on the book value
        $this->post(route('assets.store'), ['name' => 'Generator', 'location_id' => $ho->id, 'purchase_date' => now()->startOfMonth()->toDateString(), 'cost' => 60000, 'method' => 'DB', 'db_rate' => 20, 'pay' => 'OPENING', 'copies' => 2]);
        $this->assertSame(2, Asset::where('name', 'Generator')->count());
        $this->assertEquals(1000.0, \App\Services\AssetService::monthlyAmount(Asset::where('name', 'Generator')->first()));

        // move, repair, check, labels, scan
        $this->post(route('assets.act', $a), ['do' => 'transfer', 'location_id' => $ho->id, 'custodian_id' => $this->u('E-1040')->id, 'note' => 'to HO store']);
        $this->assertSame($ho->id, $a->fresh()->location_id);
        $this->post(route('assets.act', $a), ['do' => 'status', 'status' => 'REPAIR', 'note' => 'compressor']);
        $this->assertSame('REPAIR', $a->fresh()->status);
        $this->get(route('assets.show', $a))->assertOk()->assertSee('AST-00001')->assertSee('compressor')->assertSee('৳114,000.00');
        $this->get(route('assets.index', ['q' => 'AST-00001']))->assertRedirect(route('assets.show', $a));
        $this->get(route('assets.labels', ['ids' => [$a->id]]))->assertOk()->assertSee('data-code="AST-00001"', false)->assertSee(route('assets.show', $a), false);
        $firni = Item::where('code', 'MN-010')->firstOrFail();
        $this->get(route('assets.item_labels'))->assertOk()->assertSee('MN-010');
        $this->get(route('assets.item_labels', ['qty' => [$firni->id => 3]]))->assertOk()->assertSee('Print 3 labels')->assertSee('data-code="MN-010"', false);

        // sold for 100,000: book value 114,000 → loss 14,000
        $this->post(route('assets.act', $a), ['do' => 'dispose', 'amount' => 100000, 'money_account_id' => $cash->id, 'note' => 'sold'])->assertSessionHas('ok');
        $this->assertSame('DISPOSED', $a->fresh()->status);
        $this->assertEquals(0, $this->acc('1590'));
        $this->assertEquals(120000, $this->acc('1500')); // the freezer's cost is out; only the two generators (opening) are left
        $this->assertEquals(20000, $this->acc('6700'));
        $this->post(route('assets.act', $a), ['do' => 'dispose', 'amount' => 0])->assertSessionHas('error');

        // who can see it
        $this->actingAs($this->u('E-2001'))->get(route('assets.index'))->assertOk()->assertDontSee('Register asset');
        $this->actingAs($this->u('E-2011'))->get(route('assets.index'))->assertForbidden();
    }

    public function test_members_import_from_excel_and_csv_staff_owners_and_the_member_app(): void
    {
        $sa = $this->u('SA-0001');
        $md = $this->u('E-1001');
        $csv = "name,mobile,email,type\nRahim Shareholder,01711000011,rahim@example.com,owner\nKarima Khatun,1811000012,,Premium member\n{$md->name},{$md->phone},,OWNER\nNo Phone,,,OWNER\n";
        $this->actingAs($sa)->post(route('members.import'), ['type' => 'PARTNER', 'file' => UploadedFile::fake()->createWithContent('members.csv', $csv)])->assertSessionHas('error'); // one bad row, the rest saved
        $this->assertSame('OWNER', User::where('phone', '01711000011')->value('member_type'));
        $this->assertSame('PREMIUM', User::where('phone', '01811000012')->value('member_type'));
        $md->refresh();
        $this->assertSame('OWNER', $md->member_type);
        $this->assertSame('STAFF', $md->account_type); // the MD keeps every management menu
        $this->actingAs($md)->get('/')->assertOk()->assertSee('My referral sales');

        // a real Excel file (inline strings, the mobile typed as a number)
        $xlsx = tempnam(sys_get_temp_dir(), 'x').'.xlsx';
        $zip = new \ZipArchive;
        $zip->open($xlsx, \ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Owners" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Name</t></si><si><t>Mobile Number</t></si><si><t>Jamal Vendor</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            .'<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>1911000013</v></c></row>'
            .'<row r="3"><c r="A3" t="inlineStr"><is><t>Salma Partner</t></is></c><c r="B3" t="inlineStr"><is><t>01911000014</t></is></c></row>'
            .'</sheetData></worksheet>');
        $zip->close();
        $this->actingAs($sa)->post(route('members.import'), ['type' => 'VENDOR', 'file' => new UploadedFile($xlsx, 'owners.xlsx', null, null, true)])->assertSessionHas('ok');
        $this->assertSame('VENDOR', User::where('phone', '01911000013')->value('member_type'));
        $this->assertSame('Salma Partner', User::where('phone', '01911000014')->value('name'));
        $this->get(route('members.index'))->assertOk()->assertSee('Jamal Vendor')->assertSee('Rahim Shareholder');
        $this->get(route('members.cards', ['type' => 'OWNER']))->assertOk()->assertSee('data-qr="01711000011"', false)->assertDontSee('Jamal Vendor');
        $this->get(route('members.template'))->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        // only name + mobile: with a heading row, and with no heading row at all
        $this->post(route('members.import'), ['type' => 'OWNER', 'file' => UploadedFile::fake()->createWithContent('owners.csv', "Name,Mobile\nNasima Owner,01755000001\nHabib Owner,1755000002\n")])->assertSessionHas('ok');
        $this->post(route('members.import'), ['type' => 'OWNER', 'file' => UploadedFile::fake()->createWithContent('owners2.csv', "Kamal Owner,01755000003\nJamila Owner,01755000004\n")])->assertSessionHas('ok');
        foreach (['01755000001' => 'Nasima Owner', '01755000002' => 'Habib Owner', '01755000003' => 'Kamal Owner', '01755000004' => 'Jamila Owner'] as $ph => $nm) {
            $this->assertSame(['name' => $nm, 'member_type' => 'OWNER', 'email' => null], User::where('phone', $ph)->first(['name', 'member_type', 'email'])->only('name', 'member_type', 'email'));
        }
        // members are not employees
        $this->get(route('crud.index', 'users')); // (uses up the last flash message)
        $this->get(route('crud.index', 'users'))->assertOk()->assertDontSee('Rahim Shareholder')->assertSee($md->name);

        // the member's app: wallet + referral bills + their QR card
        $j = $this->postJson('/api/login', ['login' => '01711000011', 'password' => '000011'])->assertOk()->assertJsonPath('user.account_type', 'MEMBER')->json();
        $this->assertSame('Owner', $j['user']['member_type_name']);
        $this->app['auth']->forgetGuards();
        $this->withToken($j['token'])->getJson('/api/member')->assertOk()->assertJsonPath('card', '01711000011')->assertJsonPath('type', 'Owner');
        // the waiter scans the card
        $this->app['auth']->forgetGuards();
        $this->api('E-2005');
        $this->getJson('/api/waiter/referral?code=01711000011')->assertOk()->assertJsonPath('name', 'Rahim Shareholder')->assertJsonPath('self.discount', 0);
        $this->getJson('/api/waiter/referral?code=01700000999')->assertNotFound();
    }

    public function test_demo_mode_uses_its_own_database(): void
    {
        $sa = $this->u('SA-0001');
        $this->actingAs($sa)->get(route('super.demodb'))->assertOk()->assertSee('Not built yet');
        $this->post(route('super.demodb.save'), ['demo_mode' => 1])->assertSessionHas('error'); // build first
        $this->post(route('super.demodb.build'))->assertSessionHas('ok');
        $this->assertTrue(DemoDb::ready());
        $this->post(route('super.demodb.save'), ['demo_mode' => 1, 'roles' => ['cashier']])->assertSessionHas('ok');
        $this->assertTrue(DemoDb::modeOn());

        // a change made in production…
        User::where('employee_code', 'E-2008')->update(['name' => 'Production Name']);
        $this->assertNotSame('Production Name', DB::connection('demo')->table('users')->where('employee_code', 'E-2008')->value('name'));

        // the login page offers "Demo"; ticking it works in the demo database
        auth()->logout();
        $this->get('/login')->assertSee('sign in to the demo database');
        $this->post('/login', ['login' => 'E-2008', 'password' => '123456', 'demo' => 1])->assertRedirect('/');
        $this->assertSame('demo', session('db'));
        $this->get(route('profile'))->assertOk()->assertSee('DEMO DATABASE')->assertDontSee('Production Name');
        $this->post(route('logout'));

        // a production cashier (forced role) lands in demo; nothing they do reaches production
        $this->post('/login', ['login' => 'E-2011', 'password' => '123456'])->assertRedirect('/');
        $this->assertSame('demo', session('db'));
        $before = DB::connection(DemoDb::prod())->table('cashier_shifts')->count();
        $this->post(route('pos.open'), ['opening_cash' => 777]);
        $this->assertSame($before, DB::connection(DemoDb::prod())->table('cashier_shifts')->count());
        $this->assertTrue(DB::connection('demo')->table('cashier_shifts')->where('opening_cash', 777)->exists());
        $this->post(route('logout'));
        $this->post('/login', ['login' => 'E-2008', 'password' => '123456'])->assertRedirect('/');
        $this->assertNull(session('db')); // a production worker stays in production
        $this->post(route('logout'));

        // the Super Admin tests a demo account and comes back
        $this->post('/login', ['login' => 'SA-0001', 'password' => '123456']);
        $this->get(route('profile', ['db' => 'demo']))->assertOk()->assertSee('Demo database');
        $demoWorker = DB::connection('demo')->table('users')->where('employee_code', 'E-2008')->value('id');
        $this->post(route('super.switch.demo', $demoWorker))->assertRedirect('/');
        $this->get(route('profile'))->assertSee('DEMO DATABASE')->assertSee('Back to Super Admin');
        $this->post(route('switch.back'))->assertRedirect(route('profile'));
        $this->get(route('profile'))->assertDontSee('DEMO DATABASE');
        $this->assertNull(session('db'));

        // app: a demo token carries its database; demo mode off → it stops working
        $this->post(route('logout'));
        $this->app['auth']->forgetGuards();
        $j = $this->postJson('/api/login', ['login' => 'E-2008', 'password' => '123456', 'demo' => true])->assertOk()->assertJsonPath('user.demo', true)->json();
        $this->assertStringStartsWith(DemoDb::TOKEN_PREFIX, $j['token']);
        $this->app['auth']->forgetGuards();
        $this->withToken($j['token'])->getJson('/api/me')->assertOk()->assertJsonPath('demo', true)->assertJsonPath('employee_code', 'E-2008');
        $this->flushHeaders()->getJson('/api/branding')->assertJsonPath('demo_mode', true);
        DemoDb::setSetting('system.demo_mode', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($j['token'])->getJson('/api/me')->assertUnauthorized();
        $this->flushHeaders()->getJson('/api/branding')->assertJsonPath('demo_mode', false);
    }
    public function test_waiter_scans_an_owner_card_for_the_owner_himself(): void
    {
        $this->actingAs($this->u('SA-0001'))->post(route('members.store'), ['name' => 'Selim Owner', 'mobile' => '01766000001', 'type' => 'OWNER']);
        $this->post(route('members.rules.save'), ['r' => ['OWNER' => ['SELF' => ['_all' => ['d' => 15, 'c' => 2]], 'GUEST' => ['_all' => ['d' => 5, 'c' => 5]]]]]);
        $karim = $this->u('E-2005');
        $t1 = DiningTable::where('location_id', $karim->location_id)->where('name', 'T1')->firstOrFail();
        $t1->waiters()->sync([$karim->id]);
        $biryani = Item::where('code', 'MN-001')->firstOrFail(); // ৳320
        $this->api('E-2005');
        $this->getJson('/api/waiter/referral?code=01766000001')->assertOk()->assertJsonPath('self.discount', 15)->assertJsonPath('guest.commission', 5);
        $num = $this->postJson('/api/waiter/orders', ['table_id' => $t1->id, 'referral' => '01766000001', 'referral_mode' => 'SELF', 'lines' => [['item_id' => $biryani->id, 'qty' => 1]]])->assertOk()->json('number');
        $o = PosOrder::where('number', $num)->firstOrFail();
        $this->assertSame('SELF', $o->referral_mode);
        $this->assertEquals(48, $o->member_discount); // 320 × 15 %
        $this->assertEquals(round(272 * 1.05, 2), $o->total);
        // more food on the same table keeps the owner's discount
        $this->postJson('/api/waiter/orders', ['table_id' => $t1->id, 'lines' => [['item_id' => $biryani->id, 'qty' => 1]]])->assertOk();
        $this->assertEquals(96, $o->fresh()->member_discount);
    }
}
