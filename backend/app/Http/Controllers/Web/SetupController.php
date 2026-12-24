<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\BizException;
use App\Http\Controllers\Controller;
use App\Models\ApprovalRule;
use App\Models\Delegation;
use App\Models\Item;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\PosOrderLine;
use App\Models\PosPayment;
use App\Models\RequestCategory;
use App\Models\Role;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\Audit;
use App\Services\SalesBackup;
use App\Services\StaffMealService;
use App\Support\Brand;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SetupController extends Controller
{
    /** Company settings, grouped. [label, type, options|'super'] — 'super' rows only for the Super Admin. */
    public const SECTIONS = [
        'Company profile' => [
            'company.name' => ['Company name', 'text'],
            'company.name_bn' => ['Company name (বাংলা)', 'text'],
            'company.address' => ['Address', 'text'],
            'company.phone' => ['Phone', 'text'],
            'company.vat_reg' => ['VAT / BIN number', 'text'],
            'company.email' => ['Public email address', 'text'],
        ],
        'Website & cards' => [
            'web.url' => ['Public website address (card QR codes point here)', 'text'],
            'cards.valid_months' => ['A new card is valid for (months)', 'number'],
            'cards.id_qr' => ['QR code on the ID card opens', 'select', ['VERIFY' => 'The card check page (is this person really ours?)', 'WHATSAPP' => 'A WhatsApp chat']],
        ],
        'Logo & bill (POS)' => [
            'company.logo' => ['Company logo (PNG/JPG, shown on bills, web and app)', 'image'],
            'company.tagline' => ['Tagline under the name', 'text'],
            'receipt.title' => ['Bill title (e.g. INVOICE, BILL, ক্যাশ মেমো)', 'text'],
            'receipt.paper' => ['Printer paper width', 'select', ['80' => '80 mm (standard thermal)', '58' => '58 mm (small thermal)', 'A5' => 'A5 / A4 normal printer']],
            'receipt.font_size' => ['Font size (px)', 'number'],
            'receipt.copies' => ['Copies to print', 'select', ['1' => '1 · customer copy', '2' => '2 · customer + office copy']],
            'receipt.show_logo' => ['Print the logo', 'bool'],
            'receipt.show_address' => ['Print branch address', 'bool'],
            'receipt.show_phone' => ['Print branch phone', 'bool'],
            'receipt.show_vat_reg' => ['Print VAT / BIN number', 'bool'],
            'receipt.show_bn_names' => ['Print Bangla item names too', 'bool'],
            'receipt.show_cashier' => ['Print cashier name', 'bool'],
            'receipt.show_customer' => ['Print customer phone', 'bool'],
            'receipt.auto_print' => ['Open the print window automatically after payment', 'bool'],
            'receipt.footer' => ['Footer line 1', 'text'],
            'receipt.footer2' => ['Footer line 2 (small)', 'text'],
        ],
        'VAT (Mushak)' => [
            'pos.vat_percent' => ['POS VAT % (charged on the bill after discount, with the service charge)', 'number'],
            'vat.mushak_bill' => ['Print paid bills as the VAT tax invoice, Mushak-6.3 (মূসক-৬.৩ কর চালানপত্র). Needs the VAT / BIN number in Company profile.', 'bool'],
        ],
        'QR table ordering' => [
            'qr.enabled' => ['QR menu is ON (each table has a QR code customers scan)', 'bool'],
            'qr.allow_order' => ['Customers can order from the QR menu (goes straight to kitchen + POS)', 'bool'],
            'qr.allow_calls' => ['Customers can call a waiter / ask for the bill from the QR menu', 'bool'],
            'qr.branch_qr' => ['Branch QR code too (customer picks the table number)', 'bool'],
            'qr.ask_phone' => ['Ask the customer for a phone number before ordering', 'bool'],
            'qr.max_qty' => ['Max portions in one QR order (stops prank orders)', 'number'],
            'qr.welcome' => ['Welcome line on the QR menu', 'text'],
            'qr.pay_online' => ['Customers can pay from the QR menu by bKash / Nagad (cashier checks the TrxID)', 'bool'],
            'qr.bkash_number' => ['bKash merchant / personal number (leave empty = no bKash)', 'text'],
            'qr.bkash_qr' => ['bKash payment QR code (picture from the bKash merchant app)', 'image'],
            'qr.nagad_number' => ['Nagad merchant / personal number (leave empty = no Nagad)', 'text'],
            'qr.nagad_qr' => ['Nagad payment QR code (picture from the Nagad merchant app)', 'image'],
            'qr.pay_note' => ['Payment note for customers (e.g. use Payment, reference = table number)', 'text'],
        ],
        'Home delivery' => [
            'delivery.enabled' => ['Home delivery is ON (orders, delivery board, rider tasks)', 'bool'],
            'delivery.rate_default' => ['Rider bonus per delivery ৳ (default; set each branch below)', 'number'],
            'delivery.target_minutes' => ['Deliver within (minutes) — rider task due time', 'number'],
            'delivery.cashier_assigns' => ['The branch cashier can also give deliveries to riders (not only the manager)', 'bool'],
            'delivery.need_kitchen_ready' => ['Rider can pick up only after the kitchen marks it ready', 'bool'],
            'delivery.riders' => ['Who can be given a delivery', 'select', ['MARKED' => 'Staff ticked “Can do home delivery” (waiters, riders)', 'ALL' => 'Anyone working at that branch']],
            'delivery.bonus_in_payroll' => ['Add the delivery bonus to the rider’s salary (payroll)', 'bool'],
        ],
        'Mobile app' => [
            'app.server_url' => ['Server address the app should use (leave empty = this server’s address)', 'text'],
        ],
        'Waiter app' => [
            'pos.waiter_orders' => ['Waiters take orders in the mobile app (their tables) → cashier sends the KOT', 'bool'],
            'pos.waiter_direct_kot' => ['Waiter orders go straight to the kitchen (no cashier step)', 'bool'],
        ],
        'Requests & approvals' => [
            'requisitions.warehouse_hub' => ['Branch food orders go to the warehouse, which sends them to the central kitchen and delivers to the branch', 'bool'],
            'requisitions.advance_types' => ['Request types where an advance can be asked (comma separated: REPAIR,PURCHASE,EQUIPMENT)', 'text'],
        ],
        'Expiry & labels' => [
            'expiry.alert_days' => ['Warn this many days before a batch expires', 'number'],
            'expiry.label_size' => ['Label size', 'select', ['50x30' => '50 × 30 mm (label printer)', '60x40' => '60 × 40 mm', 'A4' => 'A4 sheet (3 × 8 labels)']],
        ],
        'Profit share & wallets' => [
            'profit_share.enabled' => ['Profit share on pushed products is ON (amounts per product and branch below)', 'bool'],
            'profit_share.role_split' => ['Role share is paid to', 'select', ['EACH' => 'Each person of that role who checked in that day', 'SPLIT' => 'Split equally among them']],
            'wallet.min_withdraw' => ['Minimum withdrawal ৳', 'number'],
            'wallet.methods' => ['Withdraw methods (comma separated: BKASH,NAGAD,BANK,CASH)', 'text'],
        ],
        'Members & referral commission' => [
            'referral.enabled' => ['Referral commission is ON (a POS bill with a member’s mobile number pays that member)', 'bool'],
            'members.types' => ['Member types (KEY:Name, comma separated)', 'text'],
            'members.password' => ['First password of imported members', 'select', ['LAST6' => 'Last 6 digits of their mobile number', 'MOBILE' => 'Their full mobile number']],
            'members.max_discount_percent' => ['Highest member discount % a rate may give (higher rates are refused)', 'number'],
            'members.max_commission_percent' => ['Highest commission % a rate may pay (higher rates are refused)', 'number'],
        ],
        'Fixed assets' => [
            'assets.auto_depreciate' => ['Book last month’s depreciation automatically on the 1st of every month', 'bool'],
        ],
        'Tasks & reminders' => [
            'tasks.assign_list' => ['Who shows in the “Assign task” list', 'select', ['LEADERS' => 'Direct reports + team leads/managers (no front-line crowd)', 'ALL' => 'Everyone below me']],
            'tasks.default_remind_before' => ['Default reminder before due (minutes)', 'number'],
            'tasks.high_remind_every' => ['High priority: remind every (minutes) when late', 'number'],
            'tasks.urgent_remind_every' => ['Top priority: remind every (minutes) when late', 'number'],
            'tasks.max_reminders' => ['Max automatic reminders per task', 'number'],
        ],
        'Attendance' => [
            'tracking.enabled' => ['On-duty tracking: the app shares its position while checked in; supervisors are told when someone stays outside the branch zone', 'bool'],
            'tracking.interval_minutes' => ['Tracking: send the position every (minutes)', 'number'],
            'tracking.floor_match' => ['Tracking: waiters / floor staff are roles or positions containing (comma separated)', 'text'],
            'attendance.grace_minutes' => ['Late grace minutes', 'number'],
            'attendance.no_show_minutes' => ['Tell the branch manager when someone has not come (minutes after shift start)', 'number'],
            'attendance.boss_alert' => ['If the branch manager has not come, tell their boss', 'bool'],
            'attendance.face_enabled' => ['Face attendance is ON (staff photo checked by the manager, then faces scanned on a branch phone)', 'bool'],
            'attendance.face_kiosk_roles' => ['Roles whose phone scans faces for everyone (comma separated role keys)', 'text'],
            'attendance.face_min_score' => ['Face match needed (0.50 – 0.95; higher = stricter)', 'number'],
            'attendance.max_accuracy_m' => ['Max GPS inaccuracy allowed (m)', 'number'],
            'attendance.arrival_alert_mode' => ['Arrival alert to team lead', 'select', ['EVERY' => 'Every check-in', 'LATE_ONLY' => 'Only late / proxy / remote']],
            'attendance.proxy_max' => ['Max people per proxy', 'number'],
            'attendance.lates_per_deduction' => ['Lates that equal 1 day deduction', 'number'],
            'attendance.device_binding' => ['One registered phone per employee', 'bool'],
            'attendance.test_mode' => ['TEST MODE: allow check-in outside the GPS area (super admin only)', 'bool', 'super'],
        ],
        'Salary advance' => [
            'advance.max_percent' => ['Max advance as % of basic salary', 'number'],
            'advance.max_months' => ['Max months to pay it back', 'number'],
            'advance.min_service_months' => ['Must have worked at least (months)', 'number'],
            'advance.one_open_only' => ['Only one unpaid advance at a time', 'bool'],
        ],
        'Payroll & KPI' => [
            'payroll.working_days' => ['Working days per month (day rate)', 'number'],
            'payroll.ot_multiplier' => ['Overtime multiplier', 'number'],
            'payroll.kpi_band_high' => ['KPI high band (score ≥)', 'number'], 'payroll.kpi_band_high_amount' => ['KPI high band incentive ৳', 'number'],
            'payroll.kpi_band_mid' => ['KPI mid band (score ≥)', 'number'], 'payroll.kpi_band_mid_amount' => ['KPI mid band incentive ৳', 'number'],
            'kpi.w_ontime' => ['KPI weight: task on time %', 'number'], 'kpi.w_completion' => ['KPI weight: task completion %', 'number'],
            'kpi.w_rework' => ['KPI weight: no rework %', 'number'], 'kpi.w_attendance' => ['KPI weight: attendance & punctuality %', 'number'],
        ],
        'Orders, POS & purchase' => [
            'pos.offline_enabled' => ['POS keeps selling when the network / server is down (offline bills sync later)', 'bool'],
            'pos.sync_minutes' => ['Sync offline POS bills every (minutes)', 'number'],
            'orders.cutoff_time' => ['Food order cut-off time (next day)', 'time'],
            'pos.service_charge_percent' => ['POS service charge %', 'number'],
            'pos.kot_print' => ['Print a kitchen ticket (KOT) when the cashier sends food to the kitchen (new items only for a running table)', 'bool'],
            'pos.max_total_discount_percent' => ['Maximum discount on one bill % (cashier discount + member discount together, for everyone)', 'number'],
            'pos.max_discount_amount' => ['Maximum discount on one bill ৳ (0 = no Taka limit)', 'number'],
            'pos.staff_meal' => ['Staff meals on the POS (kitchen ticket and stock use, not a sale)', 'bool'],
            'pos.staff_meal_daily' => ['Staff meal allowance per person per day ৳ (roles can differ: Setup → Staff meal allowance)', 'number'],
            'purchase.price_flag_percent' => ['Flag purchase price above last price by %', 'number'],
        ],
        'Backup server' => [], // its own fields: setup/_backup
    ];

    public static function labels(): array
    {
        return array_merge(...array_values(self::SECTIONS));
    }

    public function settings(Request $r)
    {
        abort_unless(Features::canCompanySettings($r->user()), 403, 'Company settings are managed by the Super Admin.');

        return view('setup.settings', ['sections' => self::SECTIONS]);
    }

    public function saveSettings(Request $r)
    {
        abort_unless(Features::canCompanySettings($r->user()), 403, 'Company settings are managed by the Super Admin.');
        $r->validate(['branch_logo.*' => 'image|mimes:png,jpg,jpeg,webp|max:2048']);
        foreach (self::labels() as $k => $def) {
            if (($def[2] ?? null) === 'super' && ! $r->user()->is_super_admin) {
                continue;
            }
            $field = str_replace('.', '__', $k);
            if ($def[1] === 'image') {
                if ($r->boolean($field.'__remove')) {
                    $val = '';
                } elseif ($r->hasFile($field)) {
                    $r->validate([$field => 'image|mimes:png,jpg,jpeg,webp|max:2048']);
                    $val = $k === 'company.logo' ? Brand::storeLogo($r->file($field)) : $r->file($field)->store('branding', 'public');
                } else {
                    continue;
                }
            } elseif ($def[1] === 'bool') {
                if (! $r->has($field.'__present')) {
                    continue;
                }
                $val = $r->boolean($field) ? 1 : 0;
            } else {
                $val = $r->input($field);
            }
            if ($val === null) {
                continue;
            }
            $old = Features::setting($k);
            if ((string) $old !== (string) $val) {
                Features::setSetting($k, $val);
                Audit::log('setting.changed', null, [$k => $old], [$k => $val]);
            }
        }

        // per role: how people may check in (GPS on their own phone, face on the branch phone, or both)
        if ($r->has('att_method')) {
            $methods = collect((array) $r->input('att_method'))->filter(fn ($v) => in_array($v, ['GPS', 'FACE', 'BOTH']))->all();
            $old = Features::setting('attendance.methods');
            if (json_encode($methods) !== $old) {
                Features::setSetting('attendance.methods', json_encode($methods));
                Audit::log('setting.changed', null, ['attendance.methods' => $old], ['attendance.methods' => $methods]);
            }
        }

        // per-branch bill logo (empty = the company logo)
        foreach (Location::where('type', 'BRANCH')->get() as $l) {
            $file = $r->file('branch_logo.'.$l->id);
            if ($file) {
                $new = Brand::storeLogo($file);
            } elseif ($r->boolean('branch_logo_remove.'.$l->id)) {
                $new = null;
            } else {
                continue;
            }
            if ($l->bill_logo !== $new) {
                Audit::log('setting.bill_logo', $l, ['bill_logo' => $l->bill_logo], ['bill_logo' => $new]);
                $l->update(['bill_logo' => $new]);
            }
        }

        // per-branch rider rate (Home delivery)
        foreach ((array) $r->input('branch_rate', []) as $id => $rate) {
            $l = Location::where('type', 'BRANCH')->find((int) $id);
            $new = ($rate === null || $rate === '') ? null : max(0, (float) $rate);
            if ($l && $l->delivery_rate !== $new) {
                Audit::log('setting.delivery_rate', $l, ['delivery_rate' => $l->delivery_rate], ['delivery_rate' => $new]);
                $l->update(['delivery_rate' => $new]);
            }
        }

        return $r->filled('backup__mode') ? $this->saveBackup($r) : back()->with('ok', 'Settings saved');
    }

    /** Which server is this, and how do the two talk? Its buttons save everything first, then come back to this tab. */
    private function saveBackup(Request $r): RedirectResponse
    {
        $S = SalesBackup::class;
        $set = function (string $k, string $v) {
            $old = (string) Features::setting($k, '');
            if ($old !== $v) {
                Features::setSetting($k, $v);
                Audit::log('setting.changed', null, [$k => $old], [$k => $v]);
            }
        };
        $mode = in_array($r->input('backup__mode'), ['MAIN', 'BACKUP']) ? $r->input('backup__mode') : 'OFF';
        if ($mode === 'MAIN') {
            try {
                $set('backup.url', $S::cleanUrl((string) $r->input('backup_url'), $r->root()));
            } catch (BizException $e) {
                return back()->withInput($r->only('backup_url'))->with(['settings_tab' => 'backup-server', 'error' => $e->getMessage()]);
            }
            if ($r->filled('backup_key')) {
                $S::saveSendKey(trim((string) $r->input('backup_key')));
            }
        }
        $set('backup.mode', $mode);
        if ($mode === 'BACKUP' && $r->input('backup_do') === 'key') {
            return back()->with(['settings_tab' => 'backup-server', 'ok' => 'Settings saved', 'backup_new_key' => $S::newKey()]);
        }
        if ($mode === 'MAIN' && $r->input('backup_do') === 'test') {
            $wrong = $S::on() ? $S::test() : 'Enter the backup server address first.';

            return back()->with(['settings_tab' => 'backup-server'] + ($wrong ? ['error' => $wrong] : ['ok' => 'Connected: the backup server answers and the key is right.']));
        }

        return back()->with('ok', 'Settings saved');
    }

    /** Bill preview for the "Logo & bill" settings: the latest paid POS bill, or a sample one when there is none yet. */
    public function billPreview(Request $r)
    {
        abort_unless(Features::canCompanySettings($r->user()), 403);
        $o = PosOrder::with('lines.item', 'payments.paymentMethod', 'location', 'cashier', 'table')->where('status', 'PAID')->latest('id')->first();
        if (! $o) {
            $o = new PosOrder(['number' => 'GUL-000123', 'order_type' => 'DINE_IN', 'status' => 'PAID', 'customer_phone' => '01711-000000', 'subtotal' => 870, 'discount' => 0, 'service_charge' => 0, 'vat' => 43.5, 'total' => 913.5]);
            $o->paid_at = now();
            $loc = Location::where('type', 'BRANCH')->first() ?? new Location(['name' => 'Branch']);
            $items = Item::where('type', 'MENU')->limit(3)->get();
            $lines = $items->map(fn ($i) => (new PosOrderLine(['qty' => 1, 'price' => $i->sale_price, 'total' => $i->sale_price]))->setRelation('item', $i));
            $o->setRelation('lines', $lines)->setRelation('location', $loc)->setRelation('cashier', $r->user())->setRelation('table', null)
                ->setRelation('payments', collect([(new PosPayment(['amount' => 913.5]))->setRelation('paymentMethod', new PaymentMethod(['name' => 'Cash']))]));
        }

        // ?branch=ID shows how that branch's bill looks
        if ($branch = Location::where('type', 'BRANCH')->find($r->integer('branch'))) {
            $o->setRelation('location', $branch);
        }

        return view('pos.receipt', ['o' => $o, 'preview' => true, 'tendered' => (float) $o->total < 1000 ? 1000 : 0]);
    }

    public function roles()
    {
        $roles = Role::withCount('users')->orderBy('id')->get();
        $perms = collect(config('groupops.permissions'))->map(fn ($p, $k) => ['key' => $k, 'label' => $p[0], 'feature' => $p[1], 'group' => $p[2], 'on' => Features::enabled($p[1], null, true)])->groupBy('group');
        $matrix = DB::table('role_permissions')->get()->groupBy('role_id')->map(fn ($g) => $g->pluck('permission')->all());

        return view('setup.roles', compact('roles', 'perms', 'matrix'));
    }

    public function saveRoles(Request $r)
    {
        $grid = $r->input('perm', []);
        $valid = array_keys(config('groupops.permissions'));
        $changed = 0;
        foreach (Role::all() as $role) {
            $new = array_values(array_intersect($grid[$role->id] ?? [], $valid));
            $old = $role->permissionKeys();
            sort($new);
            sort($old);
            if ($new != $old) {
                DB::table('role_permissions')->where('role_id', $role->id)->delete();
                DB::table('role_permissions')->insert(array_map(fn ($p) => ['role_id' => $role->id, 'permission' => $p], $new));
                Audit::log('role.permissions_changed', $role, ['removed' => array_values(array_diff($old, $new))], ['added' => array_values(array_diff($new, $old))]);
                $changed++;
            }
        }

        return redirect()->route('setup.roles', ['tab' => 'edit'])->with('ok', $changed ? "Permissions saved ($changed role(s) changed)" : 'No changes');
    }

    /** Daily staff meal allowance, role by role (blank = the company figure). */
    public function staffMeals(Request $r)
    {
        abort_unless($r->user()->is_super_admin, 403, 'Only the Super Admin sets the food allowance.');

        return view('setup.staff-meals', ['roles' => Role::withCount('users')->orderBy('id')->get(), 'default' => StaffMealService::companyDefault()]);
    }

    public function saveStaffMeals(Request $r)
    {
        abort_unless($r->user()->is_super_admin, 403, 'Only the Super Admin sets the food allowance.');
        $r->validate(['default' => 'required|numeric|min:0|max:100000', 'role' => 'array', 'role.*' => 'nullable|numeric|min:0|max:100000']);
        Features::setSetting('pos.staff_meal_daily', (float) $r->input('default'));
        foreach (Role::all() as $role) {
            $v = $r->input('role.'.$role->id);
            $new = $v === null || $v === '' ? null : (float) $v;
            $old = $role->meal_allowance === null ? null : (float) $role->meal_allowance;
            if ($new !== $old) {
                $role->update(['meal_allowance' => $new]);
                Audit::log('role.meal_allowance', $role, ['meal_allowance' => $old], ['meal_allowance' => $new]);
            }
        }

        return back()->with('ok', 'Food allowance saved');
    }

    public function updateRole(Request $r, Role $role)
    {
        $r->validate(['name' => 'required|max:80', 'tier' => 'required|in:T1,T2,T3,T4,FUNCTION,OFFICE', 'scope' => 'required|in:SELF,TEAM,LOCATION,ALL']);
        $before = $role->only('name', 'tier', 'scope');
        $role->update($r->only('name', 'tier', 'scope'));
        Audit::log('role.updated', $role, $before, $role->only('name', 'tier', 'scope'));

        return back()->with('ok', 'Role updated');
    }

    public function deleteRole(Role $role)
    {
        if ($role->users()->exists()) {
            return back()->with('error', 'Move the people in “'.$role->name.'” to another role first.');
        }
        DB::table('role_permissions')->where('role_id', $role->id)->delete();
        Audit::log('role.deleted', $role, $role->toArray());
        $role->delete();

        return back()->with('ok', 'Role deleted');
    }

    public function newRole(Request $r)
    {
        $r->validate(['key' => 'required|alpha_dash|unique:roles,key', 'name' => 'required']);
        $role = Role::create($r->only('key', 'name', 'tier', 'scope'));
        DB::table('role_permissions')->insert(array_map(fn ($p) => ['role_id' => $role->id, 'permission' => $p], config('groupops.self_permissions')));
        Audit::log('role.created', $role);

        return back()->with('ok', 'Role created');
    }

    public function rules()
    {
        return view('setup.rules', [
            'rules' => ApprovalRule::with('location', 'category')->orderBy('request_type')->orderBy('min_amount')->get(),
            'categories' => RequestCategory::orderBy('base_type')->orderBy('name')->get(),
            'roles' => Role::orderBy('name')->pluck('name', 'key'),
            'users' => User::where('is_super_admin', false)->where('account_type', 'STAFF')->where('status', 'ACTIVE')->orderBy('name')->pluck('name', 'id'), 'locations' => Location::orderBy('name')->pluck('name', 'id'),
        ]);
    }

    /** Save a flow: steps (approve / pay advance, with an optional "only from ৳"), and who closes it. */
    public function saveRule(Request $r)
    {
        $r->validate(['request_type' => 'required|in:'.implode(',', ApprovalService::TYPES), 'min_amount' => 'nullable|numeric', 'max_amount' => 'nullable|numeric', 'close_by' => 'nullable|in:requester,fulfiller,location_manager,role,user']);
        $levels = [];
        foreach ($r->input('levels', []) as $lv) {
            if (empty($lv['by'])) {
                continue;
            }
            $kind = ($lv['kind'] ?? 'APPROVE') === 'ADVANCE' ? 'ADVANCE' : 'APPROVE';
            $value = $lv['by'] === 'role' ? ($lv['role'] ?? null) : ($lv['by'] === 'user' ? ($lv['user'] ?? null) : null);
            if (in_array($lv['by'], ['role', 'user']) && ! $value) {
                throw new BizException('Choose the role / person for step '.(count($levels) + 1).'.');
            }
            $levels[] = array_filter(['by' => $lv['by'], 'value' => $value, 'kind' => $kind, 'label' => trim((string) ($lv['label'] ?? '')) ?: null,
                'min_amount' => $kind === 'APPROVE' && (float) ($lv['min_amount'] ?? 0) > 0 ? (float) $lv['min_amount'] : null], fn ($v) => $v !== null);
        }
        if (collect($levels)->contains('kind', 'ADVANCE') && ! array_key_exists($r->request_type, config('groupops.requisition_types'))) {
            throw new BizException('An advance step only works for requests (repair, purchase, supplies …).');
        }
        $closeBy = $r->input('close_by') ?: null;
        $closeValue = match ($closeBy) {
            'role' => $r->input('close_role'), 'user' => $r->input('close_user'), default => null
        };
        if (in_array($closeBy, ['role', 'user']) && ! $closeValue) {
            throw new BizException('Choose who closes it.');
        }
        $cat = $r->input('category_id') ?: null;
        if ($cat && ! RequestCategory::where('id', $cat)->where('base_type', $r->request_type)->exists()) {
            $cat = null;
        }
        $data = ['name' => $r->input('name') ?: null, 'request_type' => $r->request_type, 'category_id' => $cat, 'location_id' => $r->location_id ?: null,
            'min_amount' => $r->min_amount ?: 0, 'max_amount' => $r->filled('max_amount') ? $r->max_amount : null, 'levels' => $levels,
            'sla_minutes' => $r->sla_minutes ?: null, 'close_by' => $closeBy, 'close_value' => $closeValue, 'active' => $r->boolean('active', true)];
        $rule = $r->filled('id') ? tap(ApprovalRule::findOrFail($r->id))->update($data) : ApprovalRule::create($data);
        Audit::log('approval_rule.saved', $rule, null, $data);

        return back()->with('ok', 'Approval flow saved');
    }

    public function saveCategory(Request $r)
    {
        $r->validate(['base_type' => 'required|in:'.implode(',', array_keys(config('groupops.requisition_types'))), 'name' => 'required|max:80']);
        $c = RequestCategory::create($r->only('base_type', 'name', 'name_bn') + ['allow_advance' => $r->boolean('allow_advance')]);
        Audit::log('request_category.created', $c);

        return back()->with('ok', 'Category added: '.$c->name);
    }

    public function toggleCategory(RequestCategory $category)
    {
        $category->update(['active' => ! $category->active]);

        return back()->with('ok', 'Updated');
    }

    public function deleteRule(ApprovalRule $rule)
    {
        Audit::log('approval_rule.deleted', $rule, $rule->toArray());
        $rule->delete();

        return back()->with('ok', 'Rule deleted');
    }

    public function delegations()
    {
        return view('setup.delegations', ['items' => Delegation::with('fromUser', 'toUser')->latest('id')->get(), 'users' => User::where('is_super_admin', false)->where('account_type', 'STAFF')->orderBy('name')->pluck('name', 'id')]);
    }

    public function saveDelegation(Request $r)
    {
        $r->validate(['from_user_id' => 'required|different:to_user_id', 'to_user_id' => 'required', 'from_date' => 'required|date', 'to_date' => 'required|date|after_or_equal:from_date']);
        $d = Delegation::create($r->only('from_user_id', 'to_user_id', 'from_date', 'to_date'));
        Audit::log('delegation.created', $d);

        return back()->with('ok', 'Delegation saved');
    }

    public function deleteDelegation(Delegation $delegation)
    {
        $delegation->delete();

        return back()->with('ok', 'Removed');
    }

    public function geofence(Request $r, Location $location)
    {
        $r->validate(['lat' => 'required|numeric', 'lng' => 'required|numeric']);
        $location->update(['lat' => $r->lat, 'lng' => $r->lng, 'radius_m' => $r->radius_m ?: $location->radius_m]);
        Audit::log('location.geofence', $location);

        return back()->with('ok', 'GPS area updated');
    }
}
