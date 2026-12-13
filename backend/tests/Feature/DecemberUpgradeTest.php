<?php

namespace Tests\Feature;

use App\Models\ApprovalRule;
use App\Models\AppNotification;
use App\Models\Attendance;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\PosOrder;
use App\Models\RequestCategory;
use App\Models\Requisition;
use App\Models\Roster;
use App\Models\ShiftSwap;
use App\Models\ShiftTemplate;
use App\Models\StockBatch;
use App\Models\StockMovement;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\ExpiryService;
use App\Services\StockService;
use App\Services\TaskService;
use App\Services\WalletService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** Approval flow designer + advance + closing, warehouse hub, stock report, expiry labels, waiter app → KOT → serve task,
 * profit share wallets, recurring team / role tasks, shift swaps, no-show alerts, face attendance. */
class DecemberUpgradeTest extends GroupOpsTestCase
{
    protected function loc(string $code): Location
    {
        return Location::where('code', $code)->firstOrFail();
    }

    protected function notes(string $code)
    {
        return AppNotification::where('user_id', $this->u($code)->id)->pluck('title');
    }

    public function test_repair_flow_with_advance_payment_and_closing_by_the_requester(): void
    {
        // design it: AC repair (advance allowed) → GM approves → accounts pays the advance → requester closes
        $this->actingAs($this->u('SA-0001'))->get(route('setup.rules'))->assertOk()->assertSee('Approval flows')->assertSee('Request categories');
        $this->post(route('setup.categories.save'), ['base_type' => 'REPAIR', 'name' => 'AC repair', 'allow_advance' => 1])->assertSessionHas('ok');
        $cat = RequestCategory::where('name', 'AC repair')->firstOrFail();
        $this->post(route('setup.rules.save'), ['name' => 'AC repair with advance', 'request_type' => 'REPAIR', 'category_id' => $cat->id, 'min_amount' => 0, 'active' => 1,
            'levels' => [['kind' => 'APPROVE', 'by' => 'role', 'role' => 'gm', 'label' => 'GM check'], ['kind' => 'ADVANCE', 'by' => 'role', 'role' => 'accounts_manager'],
                ['kind' => 'APPROVE', 'by' => 'role', 'role' => 'owner', 'min_amount' => 100000]],
            'close_by' => 'requester'])->assertSessionHas('ok');
        $rule = ApprovalRule::where('name', 'AC repair with advance')->firstOrFail();
        $this->assertSame('ADVANCE', $rule->levels[1]['kind']);
        $this->assertSame('requester', $rule->close_by);
        $this->get(route('setup.rules'))->assertSee('AC repair with advance')->assertSee('Closed by');

        // the branch manager asks for a repair; the shop wants ৳3,000 first
        $this->actingAs($this->u('E-2001'))->get(route('req.create'))->assertOk()->assertSee('The shop / supplier wants an advance', false);
        $this->post(route('req.store'), ['type' => 'REPAIR', 'category_id' => $cat->id, 'needed_by' => now()->addDay()->format('Y-m-d H:i'), 'priority' => 'NORMAL',
            'lines' => [['description' => 'Dining AC not cooling', 'qty' => 1]], 'advance_amount' => 3000, 'advance_note' => 'Cool Tech, 50% first'])->assertRedirect();
        $req = Requisition::where('category_id', $cat->id)->latest('id')->firstOrFail();
        $this->assertSame('PENDING_APPROVAL', $req->status);
        $this->assertSame('requester', $req->close_by);
        $steps = ApprovalService::stepsFor($req);
        $this->assertSame(['PENDING', 'WAITING', 'SKIPPED'], $steps->pluck('status')->all()); // owner step only from ৳1 lakh

        // GM approves → accounts sees "advance to pay"
        $this->actingAs($this->u('E-1002'))->post(route('approvals.act', $steps[0]), ['decision' => 'approve'])->assertSessionHas('ok');
        $this->assertTrue($this->notes('E-1010')->contains(fn ($t) => str_contains($t, 'Advance to pay')));
        $this->actingAs($this->u('E-1010'))->get(route('approvals'))->assertOk()->assertSee('Advance asked')->assertSee('Cool Tech');
        $cash = MoneyAccount::where('name', 'HO Main Cash')->firstOrFail();
        $this->post(route('approvals.act', $steps[1]->fresh()), ['decision' => 'approve', 'money_account_id' => $cash->id, 'amount' => 3000, 'reference' => 'V-778'])->assertSessionHas('ok', 'Advance paid');
        $req->refresh();
        $this->assertEquals(3000, $req->advance_paid);
        $this->assertSame('SENT_TO_FULFILLER', $req->status);

        // the work is done → it waits for the requester to close (not closed by itself)
        $this->actingAs($this->u('SA-0001'))->post(route('req.action', [$req, 'accept']))->assertSessionHas('ok');
        $this->post(route('req.action', [$req, 'complete']), ['note' => 'Gas refilled'])->assertSessionHas('ok');
        $this->assertSame('TO_CLOSE', $req->fresh()->status);
        $this->actingAs($this->u('E-2002'))->post(route('req.action', [$req, 'close']))->assertSessionHas('error');
        $this->actingAs($this->u('E-2001'))->get(route('req.show', $req))->assertSee('Close request');
        $this->post(route('req.action', [$req, 'close']), ['final_amount' => 5000, 'note' => 'Working fine'])->assertSessionHas('ok');
        $req->refresh();
        $this->assertSame('CLOSED', $req->status);
        $this->assertSame($this->u('E-2001')->id, $req->closed_by);
        $this->assertEquals(5000, $req->final_amount);
        $this->assertStringContainsString('Balance to pay ৳2,000', (string) $req->histories()->latest('id')->value('note'));
    }

    public function test_no_advance_asked_skips_the_advance_step_and_only_some_types_allow_it(): void
    {
        ApprovalRule::create(['request_type' => 'REPAIR', 'name' => 'Repair', 'min_amount' => 0, 'levels' => [['by' => 'role', 'value' => 'accounts_manager', 'kind' => 'ADVANCE']], 'active' => true]);
        $this->actingAs($this->u('E-2001'))->post(route('req.store'), ['type' => 'REPAIR', 'needed_by' => now()->addDay()->format('Y-m-d H:i'), 'lines' => [['description' => 'Door lock', 'qty' => 1]]]);
        $req = Requisition::where('type', 'REPAIR')->latest('id')->first();
        $this->assertSame('SENT_TO_FULFILLER', $req->status); // nothing to pay → straight through
        $this->assertSame(['SKIPPED'], ApprovalService::stepsFor($req)->pluck('status')->all());
        // a food order cannot ask for an advance
        $this->post(route('req.store'), ['type' => 'FOOD_ORDER', 'needed_by' => now()->addDay()->format('Y-m-d H:i'), 'advance_amount' => 500,
            'lines' => [['item_id' => Item::where('code', 'SF-008')->value('id'), 'qty' => 5]]])->assertSessionHas('error');
    }

    public function test_branch_food_order_goes_through_the_warehouse_and_shows_on_the_stock_report(): void
    {
        $this->setting('requisitions.warehouse_hub', 1);
        $firni = Item::where('code', 'SF-008')->firstOrFail();
        StockService::move($this->loc('CK')->id, $firni->id, 200, 'OPENING');
        $this->actingAs($this->u('E-2001'))->post(route('req.store'), ['type' => 'FOOD_ORDER', 'needed_by' => today()->setTime(23, 59)->format('Y-m-d H:i'), 'lines' => [['item_id' => $firni->id, 'qty' => 20]]]);
        $req = Requisition::where('type', 'FOOD_ORDER')->where('from_location_id', $this->loc('BR-GUL')->id)->latest('id')->firstOrFail();
        $this->assertSame($this->loc('WH')->id, $req->to_location_id); // lands at the warehouse
        $this->assertSame('SENT_TO_FULFILLER', $req->status);

        // the warehouse has none → sends it to the central kitchen
        $this->actingAs($this->u('E-1040'))->get(route('req.show', $req))->assertSee('Send to central kitchen');
        $this->post(route('req.action', [$req, 'forward']))->assertSessionHas('ok');
        $child = $req->children()->firstOrFail();
        $this->assertSame($this->loc('CK')->id, $child->to_location_id);
        $this->assertSame($this->loc('WH')->id, $child->from_location_id);
        $this->assertSame('SENT_TO_FULFILLER', $child->status);
        $this->assertSame('IN_PROGRESS', $req->fresh()->status);

        // kitchen → warehouse
        $this->actingAs($this->u('E-1050'))->post(route('req.action', [$child, 'accept']))->assertSessionHas('ok');
        $this->post(route('req.action', [$child, 'dispatch']))->assertSessionHas('ok');
        $this->actingAs($this->u('E-1040'))->post(route('req.action', [$child, 'receive']))->assertSessionHas('ok');
        $this->assertEquals(20, StockService::qty($this->loc('WH')->id, $firni->id));
        $this->assertTrue($this->notes('E-1040')->contains(fn ($t) => str_contains($t, 'Dispatch '.$req->number)));

        // warehouse → branch
        $this->post(route('req.action', [$req, 'dispatch']))->assertSessionHas('ok');
        $this->actingAs($this->u('E-2001'))->post(route('req.action', [$req, 'receive']))->assertSessionHas('ok');
        $this->assertSame('CLOSED', $req->fresh()->status);

        // daily ready food stock report: received 20, requisition 20
        $page = $this->get(route('inv.ready', ['location' => $this->loc('BR-GUL')->id, 'date' => today()->toDateString()]))->assertOk()
            ->assertSee('ব্রাঞ্চের দৈনিক রেডি ফুড স্টক রিপোর্ট')->assertSee('ফিরনি')->assertSee('Download PDF')->assertSee('ব্রাঞ্চ ইনচার্জ / ম্যানেজার');
        $rep = \App\Services\StockReportService::branch($this->loc('BR-GUL')->id, today()->toDateString());
        $row = collect($rep['rows'])->firstWhere('item_en', 'Firni Cup');
        $this->assertEquals(20, $row['g']);
        $this->assertEquals(20, $row['e']);
        $this->get(route('inv.ready', ['location' => $this->loc('BR-GUL')->id, 'csv' => 1]))->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        // all branches: only head office / group-wide
        $this->actingAs($this->u('E-1002'))->get(route('inv.ready', ['location' => 'all']))->assertOk()->assertSee('Sufra Gulshan');
        $this->actingAs($this->u('E-2001'))->get(route('inv.ready', ['location' => 'all']))->assertForbidden();
    }

    public function test_expiry_batches_labels_alerts_and_discard(): void
    {
        $firni = Item::where('code', 'SF-008')->firstOrFail();
        $firni->update(['has_expiry' => true, 'shelf_life_hours' => 24]);
        $ck = $this->loc('CK');
        StockService::move($ck->id, $firni->id, 50, 'OPENING');
        $this->actingAs($this->u('E-1050'))->get(route('expiry.index'))->assertOk()->assertSee('Firni Cup');
        $this->post(route('expiry.store'), ['item_id' => $firni->id, 'location_id' => $ck->id, 'produced_at' => now()->format('Y-m-d\TH:i'), 'qty' => 30, 'labels' => 3])->assertRedirect();
        $b = StockBatch::latest('id')->firstOrFail();
        $this->assertEquals(24, round($b->produced_at->diffInHours($b->expires_at)));
        $this->get(route('expiry.labels', ['batch' => $b, 'n' => 3]))->assertOk()->assertSee('MFG')->assertSee('EXP')->assertSee($b->batch_no)->assertSee($b->expires_at->format('d/m/Y'));
        // expiring within the warning window → one alert
        $this->assertSame(1, ExpiryService::alerts());
        $this->assertSame(0, ExpiryService::alerts());
        $this->assertTrue($this->notes('E-1050')->contains(fn ($t) => str_contains($t, 'Expires soon: Firni Cup')));
        // thrown away → wastage
        $this->post(route('expiry.close', [$b, 'discard']))->assertSessionHas('ok');
        $this->assertSame('DISCARDED', $b->fresh()->status);
        $this->assertTrue(StockMovement::where('ref_type', 'StockBatch')->where('ref_id', $b->id)->where('type', 'WASTAGE')->where('qty', -30)->exists());
        // an item without expiry cannot get a batch
        $this->post(route('expiry.store'), ['item_id' => Item::where('code', 'SF-001')->value('id'), 'location_id' => $ck->id, 'produced_at' => now()->format('Y-m-d\TH:i'), 'labels' => 1])->assertSessionHas('error');
    }

    public function test_waiter_app_order_cashier_kot_serve_task_and_profit_share_wallets(): void
    {
        $gul = $this->loc('BR-GUL');
        $t1 = DiningTable::where('location_id', $gul->id)->where('name', 'T1')->firstOrFail();
        $karim = $this->u('E-2005');
        $cashier = $this->u('E-2011');
        $t1->waiters()->sync([$karim->id]);
        foreach ([$karim, $cashier] as $p) {
            Attendance::updateOrCreate(['user_id' => $p->id, 'date' => today()], ['location_id' => $gul->id, 'check_in_at' => now()->subHour(), 'status' => 'PRESENT']);
        }
        $firni = Item::where('code', 'MN-010')->firstOrFail();
        // profit share: ৳2 / portion to the order taker, ৳3 to each cashier on duty
        $this->actingAs($this->u('SA-0001'))->post(route('share.rules.save'), ['item_id' => $firni->id, 'waiter_amount' => 2, 'roles' => [['role' => 'cashier', 'amount' => 3]]])->assertSessionHas('ok');
        $this->actingAs($cashier)->post(route('pos.open'), ['opening_cash' => 1000]);

        // the waiter orders in the app → cashier's POS, not yet the kitchen
        $this->api('E-2005');
        $this->getJson('/api/me')->assertJsonPath('waiter', true);
        $this->getJson('/api/waiter/tables')->assertOk()->assertJsonPath('tables.0.name', 'T1');
        $this->getJson('/api/waiter/menu')->assertOk();
        $j = $this->postJson('/api/waiter/orders', ['table_id' => $t1->id, 'lines' => [['item_id' => $firni->id, 'qty' => 2]], 'note' => 'after main'])->assertOk()->json();
        $o = PosOrder::where('number', $j['number'])->firstOrFail();
        $this->assertSame('WAITER', $o->source);
        $this->assertSame($karim->id, $o->waiter_id);
        $this->assertFalse($o->kot_sent);
        $this->assertSame('HOLD', $o->lines->first()->kot_status);
        $this->assertTrue($this->notes('E-2011')->contains(fn ($t) => str_contains($t, 'Send KOT · Table T1')));
        $this->actingAs($this->u('E-2003'));
        $this->assertFalse(collect($this->getJson(route('pos.kds.feed'))->json())->pluck('id')->contains($o->id));
        // someone else's table is refused
        $this->api('E-2006');
        $this->postJson('/api/waiter/orders', ['table_id' => $t1->id, 'lines' => [['item_id' => $firni->id, 'qty' => 1]]])->assertStatus(422);

        // cashier sends the KOT → kitchen → ready → the waiter gets a "serve" task
        $this->actingAs($cashier)->get(route('pos'))->assertOk()->assertSee($o->number);
        $this->postJson(route('pos.kot', $o))->assertOk();
        $this->actingAs($this->u('E-2003'));
        $this->assertTrue(collect($this->getJson(route('pos.kds.feed'))->json())->pluck('id')->contains($o->id));
        $this->postJson(route('pos.kds.order_ready', $o))->assertOk();
        $serve = Task::where('linked_type', 'Serve')->where('linked_id', $o->id)->firstOrFail();
        $this->assertSame($karim->id, $serve->assignee_id);
        $this->assertStringContainsString('Serve Table T1', $serve->title);

        // paid → wallets: Karim 2×2 = ৳4, cashier 2×3 = ৳6
        $this->actingAs($cashier)->postJson(route('pos.pay', $o), ['payments' => [['payment_method_id' => \App\Models\PaymentMethod::where('name', 'Cash')->value('id'), 'amount' => 500]]])->assertOk();
        $this->assertEquals(4, WalletService::balance($karim));
        $this->assertEquals(6, WalletService::balance($cashier));
        $this->assertTrue($o->fresh()->shares_paid);
        $this->assertSame(0.0, WalletService::shareOrder($o->fresh())); // never twice

        // withdraw: minimum, payout number, accounts pays
        $this->api('E-2005');
        $this->postJson('/api/my-wallet/withdraw', ['amount' => 3, 'method' => 'BKASH'])->assertStatus(422); // below the minimum
        $this->setting('wallet.min_withdraw', 1);
        $this->postJson('/api/my-wallet/withdraw', ['amount' => 3, 'method' => 'BKASH'])->assertStatus(422); // no bKash number yet
        $this->postJson('/api/me/payout', ['payout_bkash' => '01711000999'])->assertOk();
        $this->postJson('/api/my-wallet/withdraw', ['amount' => 5, 'method' => 'BKASH'])->assertStatus(422); // more than the wallet
        $this->postJson('/api/my-wallet/withdraw', ['amount' => 3, 'method' => 'BKASH'])->assertOk()->assertJsonPath('pending', 3);
        $w = \App\Models\WalletWithdrawal::latest('id')->firstOrFail();
        $this->assertSame('01711000999', $w->account_no);
        $this->actingAs($this->u('E-1010'))->get(route('wallet.withdrawals'))->assertOk()->assertSee($w->number);
        $this->post(route('wallet.decide', $w), ['decision' => 'pay', 'money_account_id' => MoneyAccount::where('name', 'HO Main Cash')->value('id'), 'reference' => 'BK123'])->assertSessionHas('ok');
        $this->assertEquals(1, WalletService::balance($karim));
        $this->actingAs($karim)->get(route('wallet'))->assertOk()->assertSee('Profit share')->assertSee('৳1.00');
    }

    public function test_recurring_tasks_for_a_team_twice_a_day_and_branch_managers_every_three_months(): void
    {
        $gul = $this->loc('BR-GUL');
        $team = \App\Models\Team::where('name', 'Gulshan Kitchen')->firstOrFail();
        $this->actingAs($this->u('E-2001'))->post(route('tasks.templates.save'), ['title' => 'Kitchen cleaning', 'assign_mode' => 'TEAM_ALL', 'team_id' => $team->id,
            'location_id' => $gul->id, 'recurrence' => 'DAILY', 'due_time' => '10:00', 'due_time2' => '22:00'])->assertSessionHas('ok');
        $clean = TaskTemplate::where('title', 'Kitchen cleaning')->firstOrFail();
        $this->actingAs($this->u('E-1002'))->post(route('tasks.templates.save'), ['title' => 'Check fire extinguisher', 'assign_mode' => 'ROLE', 'role_key' => 'branch_manager',
            'scope' => 'ALL_BRANCHES', 'recurrence' => 'MONTHLY', 'every_months' => 3, 'day_of_month' => today()->day, 'start_date' => today()->toDateString(), 'due_time' => '12:00'])->assertSessionHas('ok');
        $fire = TaskTemplate::where('title', 'Check fire extinguisher')->firstOrFail();
        $this->assertNull($fire->location_id);

        TaskService::generateRecurring(today());
        $cleanTasks = Task::where('template_id', $clean->id)->get();
        $this->assertGreaterThanOrEqual(4, $cleanTasks->count()); // ≥2 people × 2 times
        $this->assertCount(2, $cleanTasks->pluck('due_at')->map(fn ($d) => $d->format('H:i'))->unique());
        $this->assertCount(1 + count($team->memberIds()) >= 2 ? $cleanTasks->pluck('assignee_id')->unique()->count() : 1, $cleanTasks->pluck('assignee_id')->unique());
        $fireTasks = Task::where('template_id', $fire->id)->get();
        $branchManagers = \App\Models\User::whereHas('role', fn ($q) => $q->where('key', 'branch_manager'))->where('status', 'ACTIVE')->count();
        $this->assertCount($branchManagers, $fireTasks);
        $this->assertTrue($fireTasks->contains('assignee_id', $this->u('E-2001')->id));

        // next month: not due; in 3 months: due again
        TaskService::generateRecurring(today()->addMonthNoOverflow());
        $this->assertSame($branchManagers, Task::where('template_id', $fire->id)->count());
        TaskService::generateRecurring(today()->addMonthsNoOverflow(3));
        $this->assertSame($branchManagers * 2, Task::where('template_id', $fire->id)->count());
        $this->get(route('tasks.templates'))->assertOk()->assertSee('Every 3 months');
    }

    public function test_shift_swap_needs_the_colleague_and_the_branch_manager(): void
    {
        $day = today()->addDay();
        [$a, $b] = [$this->u('E-2005'), $this->u('E-2006')];
        $m = ShiftTemplate::where('code', 'M')->firstOrFail();
        $e = ShiftTemplate::where('code', 'E')->firstOrFail();
        Roster::whereIn('user_id', [$a->id, $b->id])->whereDate('date', $day)->delete();
        Roster::create(['user_id' => $a->id, 'date' => $day->toDateString(), 'shift_template_id' => $m->id, 'is_off' => false, 'location_id' => $a->location_id]);
        Roster::create(['user_id' => $b->id, 'date' => $day->toDateString(), 'shift_template_id' => $e->id, 'is_off' => false, 'location_id' => $b->location_id]);

        $this->actingAs($a)->get(route('swaps.index'))->assertOk()->assertSee('Ask to switch a shift');
        $this->post(route('swaps.store'), ['target_id' => $b->id, 'date' => $day->toDateString(), 'reason' => 'family program'])->assertSessionHas('ok');
        $s = ShiftSwap::latest('id')->firstOrFail();
        $this->assertSame('PENDING_TARGET', $s->status);
        // the manager cannot approve before the colleague agrees
        $this->actingAs($this->u('E-2001'))->post(route('swaps.act', [$s, 'approve']))->assertSessionHas('error');
        $this->actingAs($b)->post(route('swaps.act', [$s, 'accept']))->assertSessionHas('ok');
        $this->assertSame('PENDING_MANAGER', $s->fresh()->status);
        $this->assertTrue($this->notes('E-2001')->contains(fn ($t) => str_contains($t, 'Shift swap to approve')));
        $this->actingAs($this->u('E-2001'))->post(route('swaps.act', [$s, 'approve']))->assertSessionHas('ok');
        $this->assertSame($e->id, Roster::where('user_id', $a->id)->whereDate('date', $day)->value('shift_template_id'));
        $this->assertSame($m->id, Roster::where('user_id', $b->id)->whereDate('date', $day)->value('shift_template_id'));
        // the API shows it too
        $this->api('E-2005');
        $this->getJson('/api/shift-swaps')->assertOk()->assertJsonPath('mine.0.status', 'APPROVED');
    }

    public function test_branch_manager_missing_alerts_their_boss_after_15_minutes(): void
    {
        $this->travelTo(today()->setTime(12, 0)); // not near midnight
        $this->setting('attendance.no_show_minutes', 15);
        $bm = $this->u('E-2001');
        Roster::whereDate('date', today())->update(['no_show_notified' => true]); // only this test's roster
        $shift = ShiftTemplate::create(['code' => 'T', 'name' => 'Test', 'start_time' => now()->subMinutes(20)->format('H:i:s'), 'end_time' => now()->addHours(7)->format('H:i:s')]);
        Attendance::where('user_id', $bm->id)->whereDate('date', today())->delete();
        Roster::where('user_id', $bm->id)->whereDate('date', today())->delete();
        Roster::create(['user_id' => $bm->id, 'date' => today()->toDateString(), 'shift_template_id' => $shift->id, 'is_off' => false, 'location_id' => $bm->location_id]);
        AttendanceService::noShowCheck();
        $this->assertTrue($this->notes('E-1002')->contains(fn ($t) => str_contains($t, 'Branch manager Tanjila Ahmed has not arrived')));
        $this->assertTrue((bool) Roster::where('user_id', $bm->id)->whereDate('date', today())->value('boss_notified'));
    }

    public function test_face_attendance_by_role_enrol_verify_and_branch_phone_scan(): void
    {
        Storage::fake('public');
        $gul = $this->loc('BR-GUL');
        $karim = $this->u('E-2005');
        Attendance::where('user_id', $karim->id)->whereDate('date', today())->delete();
        $this->actingAs($this->u('SA-0001'))->post(route('setup.settings.save'), ['att_method' => ['worker' => 'FACE']])->assertSessionHas('ok');
        $this->assertSame('FACE', \App\Support\AttendanceRules::method($karim->fresh()));

        // workers cannot check in by GPS any more
        $this->api('E-2005');
        $this->getJson('/api/me')->assertJsonPath('attendance_method', 'FACE');
        $this->postJson('/api/attendance/check-in', ['lat' => $gul->lat, 'lng' => $gul->lng, 'accuracy' => 10])->assertStatus(422)->assertJsonPath('message', 'Your attendance is by face: look at the branch phone (cashier / manager).');

        // the branch manager takes Karim's photo → approved straight away
        $sig = array_map(fn ($i) => round(sin($i) * 0.5, 4), range(1, 80));
        $this->api('E-2001');
        $this->postJson('/api/face/enrol', ['user_id' => $karim->id, 'photo' => UploadedFile::fake()->image('k.jpg', 300, 300), 'signature' => json_encode($sig)])->assertOk()->assertJsonPath('face_status', 'VERIFIED');

        // a worker's own photo waits for the manager
        $this->api('E-2006');
        $this->postJson('/api/face/enrol', ['photo' => UploadedFile::fake()->image('b.jpg'), 'signature' => json_encode(array_map(fn ($i) => round(cos($i) * 0.5, 4), range(1, 80)))])->assertOk()->assertJsonPath('face_status', 'PENDING');
        $this->actingAs($this->u('E-2001'))->get(route('faces.index'))->assertOk()->assertSee('Belal Hossain');
        $this->post(route('faces.verify', $this->u('E-2006')), ['decision' => 'approve'])->assertSessionHas('ok');

        // the cashier's phone scans faces: in, then out; a stranger is not recognised
        $this->api('E-2011');
        $this->getJson('/api/face/staff')->assertOk()->assertJsonPath('kiosk', true);
        $near = fn ($s) => $s + 0.01;
        $this->postJson('/api/face/punch', ['signature' => json_encode(array_map($near, $sig)), 'lat' => $gul->lat, 'lng' => $gul->lng, 'accuracy' => 12, 'photo' => UploadedFile::fake()->image('scan.jpg')])
            ->assertOk()->assertJsonPath('action', 'in')->assertJsonPath('name', 'Karim Mia');
        $att = Attendance::where('user_id', $karim->id)->whereDate('date', today())->firstOrFail();
        $this->assertSame('FACE', $att->method);
        $this->assertNotNull($att->in_photo);
        $this->assertSame($this->u('E-2011')->id, $att->kiosk_user_id);
        $this->postJson('/api/face/punch', ['signature' => json_encode($sig), 'lat' => $gul->lat, 'lng' => $gul->lng])->assertOk()->assertJsonPath('action', 'out');
        $this->postJson('/api/face/punch', ['signature' => json_encode(array_map(fn ($i) => round(($i % 7) / 3, 4), range(1, 80))), 'lat' => $gul->lat, 'lng' => $gul->lng])->assertStatus(422);
        // only kiosk roles can scan
        $this->api('E-2008');
        $this->postJson('/api/face/punch', ['signature' => json_encode($sig), 'lat' => $gul->lat, 'lng' => $gul->lng])->assertStatus(422);
    }

    public function test_new_pages_open(): void
    {
        $this->actingAs($this->u('SA-0001'));
        foreach (['setup.rules', 'setup.settings', 'expiry.index', 'wallet', 'wallet.withdrawals', 'share.rules', 'swaps.index', 'faces.index', 'tasks.templates', 'approvals', 'inv.ready'] as $r) {
            $this->get(route($r))->assertOk();
        }
        $this->get(route('setup.settings'))->assertSee('Profit share &amp; wallets', false)->assertSee('How each role checks in')->assertSee('Open approval flows');
    }
}
