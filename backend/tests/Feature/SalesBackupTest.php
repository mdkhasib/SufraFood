<?php

namespace Tests\Feature;

use App\Models\BackupSale;
use App\Models\BackupSource;
use App\Models\Item;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\User;
use App\Services\SalesBackup;
use App\Support\Features;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\Http;

/** Two servers: the main one sends its bills, the backup one receives and keeps them. */
class SalesBackupTest extends GroupOpsTestCase
{
    private const URL = 'https://backup.example.com';

    private function beMain(): void
    {
        $this->setting('backup.url', self::URL);
        SalesBackup::saveSendKey('sbk_test');
        $this->setting('backup.mode', 'MAIN');
    }

    private function cashier(): User
    {
        $cashier = $this->u('E-2011');
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 500]);

        return $cashier;
    }

    private function sell(int $qty = 1): PosOrder
    {
        $item = Item::where('code', 'MN-001')->firstOrFail();
        $cash = PaymentMethod::where('type', 'CASH')->firstOrFail();
        $id = $this->postJson(route('pos.store'), ['order_type' => 'TAKEAWAY', 'customer_phone' => '01711000000', 'lines' => [['item_id' => $item->id, 'qty' => $qty]]])->assertOk()->json('order.id');
        $this->postJson(route('pos.pay', $id), ['payments' => [['payment_method_id' => $cash->id, 'amount' => 5000]]])->assertOk();

        return PosOrder::findOrFail($id);
    }

    /** a backup server that keeps everything it is sent */
    private function fakeBackupServer(): void
    {
        Http::preventStrayRequests();
        Http::fake([self::URL.'/api/backup/sales' => fn (Sent $r) => Http::response(['ok' => true, 'stored' => array_column($r['sales'], 'id')])]);
    }

    private function bill(array $with = []): array
    {
        return $with + ['id' => 7, 'number' => 'POS-000007', 'status' => 'PAID', 'order_type' => 'TAKEAWAY', 'branch' => 'Sufra Gulshan', 'cashier' => '=Rana', 'subtotal' => 320, 'discount' => 0, 'vat' => 16, 'total' => 336,
            'created_at' => '2026-12-14T20:00:00+06:00', 'paid_at' => '2026-12-14T20:30:00+06:00', 'lines' => [['code' => 'MN-001', 'name' => 'Kacchi Biryani', 'qty' => 1, 'price' => 320, 'total' => 320]], 'payments' => [['method' => 'Cash', 'amount' => 336]]];
    }

    private function deliver(array $sales, ?string $key)
    {
        return $this->withToken((string) $key)->postJson('/api/backup/sales', ['server_id' => 'main-1', 'name' => 'Sufra Food Ltd', 'main_bills' => 2, 'main_total' => 1000, 'sales' => $sales]);
    }

    public function test_backup_icon_needs_main_mode_and_a_backup_address(): void
    {
        $this->cashier();
        $o = $this->sell();
        $this->get(route('pos'))->assertOk()->assertSee('Last 5 sales')->assertSee('Send backup');
        $this->getJson(route('pos.recent'))->assertOk()->assertJsonPath('backup', false)->assertJsonPath('sales.0.number', $o->number);
        $this->postJson(route('pos.backup'))->assertStatus(422);

        $this->setting('backup.mode', 'MAIN');
        $this->getJson(route('pos.recent'))->assertJsonPath('backup', false);
        $this->setting('backup.url', self::URL);
        $this->getJson(route('pos.recent'))->assertJsonPath('backup', true);
        $this->setting('backup.mode', 'BACKUP');
        $this->getJson(route('pos.recent'))->assertJsonPath('backup', false);
    }

    public function test_one_click_sends_every_waiting_bill_once(): void
    {
        $this->beMain();
        $this->cashier();
        PosOrder::query()->update(['backed_up_at' => now()]); // the demo bills are already there
        $a = $this->sell();
        $b = $this->sell(2);
        $updated = $a->updated_at;
        $this->fakeBackupServer();

        $this->getJson(route('pos.recent'))->assertJsonPath('waiting', 2)->assertJsonCount(5, 'sales');
        $this->postJson(route('pos.backup'))->assertOk()->assertExactJson(['sent' => 2, 'left' => 0]);
        Http::assertSent(function (Sent $r) use ($a, $b) {
            return $r->hasHeader('Authorization', 'Bearer sbk_test') && array_column($r['sales'], 'number') === [$a->number, $b->number]
                && $r['sales'][1]['lines'][0]['qty'] == 2 && $r['sales'][0]['payments'][0]['amount'] == $a->total
                && $r['main_bills'] === PosOrder::whereIn('status', SalesBackup::FINAL)->count();
        });
        $this->assertEquals($updated, $a->fresh()->updated_at);

        $this->postJson(route('pos.backup'))->assertOk()->assertExactJson(['sent' => 0, 'left' => 0]);
        Http::assertSentCount(1);
    }

    public function test_only_the_ticked_bills_are_sent(): void
    {
        $this->beMain();
        $this->cashier();
        PosOrder::query()->update(['backed_up_at' => now()]);
        $a = $this->sell();
        $b = $this->sell(2);
        $this->fakeBackupServer();
        $this->get(route('pos'))->assertSee('Tick every bill not backed up yet');

        $this->postJson(route('pos.backup'), ['ids' => [$b->id]])->assertOk()->assertExactJson(['sent' => 1, 'left' => 1]);
        Http::assertSent(fn (Sent $r) => array_column($r['sales'], 'number') === [$b->number]);
        $this->assertNull($a->fresh()->backed_up_at);

        // a bill already backed up, or of another branch, is not sent again
        $other = PosOrder::where('location_id', '!=', $a->location_id)->whereIn('status', SalesBackup::FINAL)->value('id');
        $this->postJson(route('pos.backup'), ['ids' => array_filter([$b->id, $other])])->assertOk()->assertExactJson(['sent' => 0, 'left' => 1]);
        $this->postJson(route('pos.backup'), ['ids' => ['x']])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_a_cashier_sends_only_the_bills_of_the_own_branch(): void
    {
        $this->beMain();
        $cashier = $this->cashier();
        $mine = $this->sell();
        PosOrder::query()->update(['backed_up_at' => now()]);
        $other = PosOrder::where('location_id', '!=', $cashier->location_id)->whereIn('status', SalesBackup::FINAL)->first()
            ?? tap($mine->replicate(), fn ($o) => $o->fill(['number' => 'OTHER-1', 'location_id' => Location::where('type', 'BRANCH')->where('id', '!=', $cashier->location_id)->value('id')])->save());
        PosOrder::whereKey($other->id)->update(['backed_up_at' => null]);
        $this->fakeBackupServer();

        $this->postJson(route('pos.backup'))->assertOk()->assertJsonPath('sent', 0);
        $this->actingAs($this->u('SA-0001'))->postJson(route('pos.backup'))->assertOk()->assertJsonPath('sent', 1);
    }

    public function test_a_bill_that_changes_goes_again(): void
    {
        $this->cashier();
        $o = $this->sell();
        $o->update(['backed_up_at' => now()]);
        $o->update(['customer_name' => 'Karim']);
        $this->assertNotNull($o->fresh()->backed_up_at);
        $o->update(['status' => 'VOID', 'void_reason' => 'test']);
        $this->assertNull($o->fresh()->backed_up_at);
    }

    public function test_bills_stay_waiting_when_the_backup_server_fails(): void
    {
        $this->beMain();
        $this->cashier();
        $this->sell();
        $waiting = $this->getJson(route('pos.recent'))->json('waiting');
        Http::preventStrayRequests();
        Http::fake([self::URL.'/api/backup/sales' => Http::sequence()->pushFailedConnection()->push(['message' => 'x'], 401)->push('<html>', 200)->push('', 500)->push(['ok' => true, 'stored' => []])]);

        foreach (['does not answer', 'refused the key', 'No backup server found', 'had a problem (500)', 'did not keep'] as $why) {
            $this->assertStringContainsString($why, $this->postJson(route('pos.backup'))->assertStatus(422)->json('message'));
        }
        $this->getJson(route('pos.recent'))->assertJsonPath('waiting', $waiting);
    }

    public function test_backup_server_takes_bills_only_with_its_key_and_mode(): void
    {
        $this->deliver([$this->bill()], null)->assertStatus(401);
        $key = SalesBackup::newKey();
        $this->assertDatabaseMissing('settings', ['value' => $key]);
        $this->deliver([$this->bill()], $key)->assertStatus(403);
        $this->setting('backup.mode', 'BACKUP');
        $this->deliver([$this->bill()], 'wrong')->assertStatus(401);
        $this->deliver([['id' => 7]], $key)->assertStatus(422);
        $this->assertSame(0, BackupSale::count());
        $this->deliver([$this->bill()], $key)->assertOk()->assertExactJson(['ok' => true, 'stored' => [7]]);

        SalesBackup::newKey();
        $this->withToken($key)->getJson('/api/backup/ping')->assertStatus(401);
    }

    public function test_received_bills_are_kept_once_apart_from_own_sales_with_their_history(): void
    {
        $this->setting('backup.mode', 'BACKUP');
        $key = SalesBackup::newKey();
        $orders = PosOrder::count();
        $this->deliver([$this->bill()], $key)->assertOk();
        $this->deliver([$this->bill()], $key)->assertOk();
        $sale = BackupSale::sole();
        $this->assertNull($sale->earlier);
        $this->assertSame('Kacchi Biryani', $sale->data['lines'][0]['name']);
        $this->assertSame($orders, PosOrder::count());

        $this->deliver([$this->bill(['status' => 'VOID', 'void_reason' => 'wrong bill'])], $key)->assertOk();
        $this->assertSame('VOID', $sale->fresh()->status);
        $this->assertSame('PAID', $sale->fresh()->earlier[0]['data']['status']);
        $this->assertSame(2, BackupSource::sole()->main_bills);
    }

    public function test_backup_list_is_for_accounts_and_admins_on_the_backup_server(): void
    {
        $sa = $this->u('SA-0001');
        $this->actingAs($sa)->get(route('backup.index'))->assertForbidden();
        $this->setting('backup.mode', 'BACKUP');
        $this->deliver([$this->bill(), $this->bill(['id' => 8, 'number' => 'POS-000008', 'status' => 'VOID', 'branch' => 'Sufra Banani'])], SalesBackup::newKey())->assertOk();
        $this->flushHeaders();

        $this->actingAs($sa)->get(route('backup.index'))->assertOk()->assertSee('POS-000007')->assertSee('POS-000008')->assertSee('Complete')->assertSee('336.00');
        $this->get(route('backup.index', ['branch' => 'Sufra Banani', 'from' => '2026-12-14', 'to' => '2026-12-14']))->assertSee('POS-000008')->assertDontSee('POS-000007');
        $this->get(route('backup.index', ['from' => '2026-12-15']))->assertDontSee('POS-000007');
        $this->get(route('backup.show', BackupSale::first()))->assertOk()->assertSee('Kacchi Biryani');
        $csv = $this->get(route('backup.csv'))->assertOk()->streamedContent();
        $this->assertStringContainsString('Kacchi Biryani x1', $csv);
        $this->assertStringContainsString("'=Rana", $csv);

        $this->actingAs($this->u('E-2011'))->get(route('backup.index'))->assertForbidden();
        $this->get(route('backup.csv'))->assertForbidden();
        $this->get(route('backup.show', BackupSale::first()))->assertForbidden();
    }

    public function test_company_settings_connect_the_two_servers(): void
    {
        $this->actingAs($this->u('SA-0001'));
        $save = fn (array $d) => $this->from(route('setup.settings'))->post(route('setup.settings.save'), $d);

        // backup server: endpoint + key
        $key = $save(['backup__mode' => 'BACKUP', 'backup_do' => 'key'])->assertSessionHas('backup_new_key')->getSession()->get('backup_new_key');
        $this->assertTrue(SalesBackup::keyFits($key));
        $this->get(route('setup.settings'))->assertOk()->assertSee($key)->assertSee('/api/backup/sales');
        $this->get(route('setup.settings'))->assertDontSee($key);

        // main server: a wrong address is refused and changes nothing
        foreach (['http://backup.example.com', 'ftp://x.com', 'https://', url('/')] as $bad) {
            $save(['backup__mode' => 'MAIN', 'backup_url' => $bad])->assertSessionHas('error');
            $this->assertSame('BACKUP', SalesBackup::mode());
        }
        Http::preventStrayRequests();
        Http::fake([self::URL.'/api/backup/ping' => Http::response(['ok' => true])]);
        $save(['backup__mode' => 'MAIN', 'backup_url' => self::URL.'/api/backup/sales', 'backup_key' => 'sbk_secret', 'backup_do' => 'test'])->assertSessionHas('ok', fn ($m) => str_contains($m, 'Connected'));
        $this->assertSame(self::URL, Features::setting('backup.url'));
        $this->assertDatabaseMissing('settings', ['value' => 'sbk_secret']);
        $this->assertTrue(SalesBackup::on());

        // the key stays when the field is left empty; an empty address hides the icon
        $save(['backup__mode' => 'MAIN', 'backup_url' => ''])->assertSessionHas('ok');
        $this->assertTrue(SalesBackup::hasSendKey());
        $this->assertFalse(SalesBackup::on());

        $this->actingAs($this->u('E-2011'))->post(route('setup.settings.save'), ['backup__mode' => 'OFF'])->assertForbidden();
    }
}
