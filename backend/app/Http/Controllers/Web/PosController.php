<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\CashierShift;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Location;
use App\Models\PaymentMethod;
use App\Models\PosOrder;
use App\Models\PosOrderLine;
use App\Services\Audit;
use App\Services\DeliveryService;
use App\Services\MemberService;
use App\Services\PosService;
use App\Services\PosSyncService;
use App\Services\QrOrderService;
use App\Services\StaffMealService;
use App\Services\TableWaiterService;
use App\Services\WaiterOrderService;
use App\Support\Brand;
use App\Support\Delivery;
use App\Support\Features;
use Illuminate\Http\Request;

class PosController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();
        $shift = PosService::currentShift($u);
        $menu = Item::where('type', 'MENU')->where('active', true)->orderBy('category')->orderBy('name')->get(['id', 'code', 'name', 'name_bn', 'category', 'sale_price', 'image'])
            ->map(fn ($i) => $i->only(['id', 'code', 'name', 'name_bn', 'category', 'sale_price']) + ['img' => $i->imageUrl()]);
        $tables = DiningTable::where('location_id', $shift?->location_id ?? $u->location_id)->get(['id', 'name', 'seats']);
        $methods = PaymentMethod::where('active', true)->get(['id', 'name', 'type']);
        $open = $shift ? PosOrder::with('lines.item', 'table', 'waiter', 'referrer')->where(fn ($w) => $w->where('cashier_shift_id', $shift->id)->orWhere(fn ($x) => $x->where('location_id', $shift->location_id)->whereIn('source', ['QR', 'WAITER'])))->where('status', 'OPEN')->where(fn ($w) => $w->whereNull('delivery_status')->orWhereIn('delivery_status', ['COOKING', 'READY']))->get() : collect();
        $branches = $u->isGroupWide() ? Location::where('type', 'BRANCH')->get() : collect();
        $cfg = ['vat' => (float) Features::setting('pos.vat_percent', 5), 'sc' => (float) Features::setting('pos.service_charge_percent', 0), 'discount_limit' => $u->is_super_admin ? 100 : (float) ($u->discount_limit ?? 0), 'delivery' => Delivery::on(), 'qr' => (QrOrderService::on() || WaiterOrderService::on()) && $u->hasPerm('pos.table_calls'),
            'offline' => (bool) (int) Features::setting('pos.offline_enabled', 1), 'sync_minutes' => max(1, (int) Features::setting('pos.sync_minutes', 10)),
            'user' => ['id' => $u->id, 'code' => $u->employee_code, 'name' => $u->name], 'location_id' => $shift?->location_id,
            'receipt' => $shift ? static::receiptCfg($shift->location) : null];
        $deliveriesOpen = $cfg['delivery'] ? PosOrder::where('location_id', $shift?->location_id ?? $u->location_id)->where(fn ($w) => $w->whereIn('delivery_status', ['COOKING', 'READY'])->whereNull('rider_id')->orWhere(fn ($x) => $x->where('delivery_status', 'DELIVERED')->where('status', 'OPEN')))->count() : 0;

        // waiters the cashier can put on a bill (table waiters first)
        $waiters = $shift ? TableWaiterService::candidates($shift->location_id)->map(fn ($w) => ['id' => $w->id, 'name' => $w->name])->values() : collect();
        $cfg['referral'] = MemberService::on();
        $cfg['member_rates'] = $cfg['referral'] ? MemberService::ratesForPos() : [];
        $cfg['max_pct'] = PosService::maxDiscountPercent();
        $cfg['max_amt'] = max(0, (float) Features::setting('pos.max_discount_amount', 0));
        $cfg['kot_print'] = (bool) (int) Features::setting('pos.kot_print', 1);
        $cfg['staff_meal'] = $shift && StaffMealService::on();
        $cfg['staff'] = $cfg['staff_meal'] ? StaffMealService::branchStaff($shift->location_id) : [];

        return view('pos.index', compact('shift', 'menu', 'tables', 'methods', 'open', 'cfg', 'branches', 'deliveriesOpen', 'waiters'));
    }

    /** Bill settings for printing offline bills in the browser (same layout as the server bill). */
    protected static function receiptCfg(?Location $loc): array
    {
        $S = fn ($k, $d = null) => Features::setting($k, $d);
        $logo = (int) $S('receipt.show_logo', 1) ? Brand::logoData($loc) : null;

        return [
            'name' => Brand::branchName($loc), 'tagline' => $S('company.tagline'), 'branch' => $loc?->name,
            'address' => (int) $S('receipt.show_address', 1) ? ($loc?->address ?: $S('company.address')) : null,
            'phone' => (int) $S('receipt.show_phone', 1) ? ($loc?->phone ?: $S('company.phone')) : null,
            'vat_reg' => (int) $S('receipt.show_vat_reg', 1) ? $S('company.vat_reg') : null,
            'title' => $S('receipt.title') ?: 'INVOICE', 'footer' => $S('receipt.footer'), 'footer2' => $S('receipt.footer2'),
            'paper' => (string) $S('receipt.paper', '80'), 'font' => max(8, min(20, (int) $S('receipt.font_size', 12))),
            'show_cashier' => (bool) (int) $S('receipt.show_cashier', 1), 'show_customer' => (bool) (int) $S('receipt.show_customer', 1),
            'logo' => $logo && strlen($logo) < 200000 ? $logo : null,
        ];
    }

    /** Is the server reachable (and am I still logged in)? Also hands out a fresh CSRF token for syncing. */
    public function ping(Request $r)
    {
        return ['ok' => true, 'csrf' => csrf_token(), 'user_id' => $r->user()->id, 'time' => now()->toIso8601String(),
            'offline' => (bool) (int) Features::setting('pos.offline_enabled', 1)];
    }

    /** Offline bills from this POS computer → real sales (idempotent by bill id). */
    public function sync(Request $r)
    {
        $res = PosSyncService::sync($r->user(), (array) $r->input('orders', []));
        $ok = count(array_filter($res, fn ($x) => $x['ok']));

        return ['message' => $ok.' of '.count($res).' offline bill(s) synced', 'results' => $res];
    }

    public function open(Request $r)
    {
        PosService::openShift($r->user(), (float) $r->input('opening_cash', 0), $r->input('location_id') ? (int) $r->location_id : null);

        return back()->with('ok', 'Shift opened');
    }

    public function close(Request $r)
    {
        $s = PosService::closeShift(PosService::currentShift($r->user()) ?? abort(404), $r->user(), (float) $r->counted_cash);

        return back()->with($s->difference == 0 ? 'ok' : 'error', 'Shift closed · expected ৳'.number_format($s->expected_cash).' counted ৳'.number_format($s->counted_cash).' · difference ৳'.number_format($s->difference, 2));
    }

    public function store(Request $r)
    {
        $o = PosService::createOrder($r->user(), $r->only('order_type', 'dining_table_id', 'customer_phone', 'customer_name', 'delivery_address', 'delivery_area', 'delivery_note', 'discount', 'lines', 'waiter_id', 'referral', 'referral_mode'));

        return response()->json(['message' => 'Order '.$o->number.' sent to kitchen', 'order' => $o->load('table', 'waiter', 'referrer')]);
    }

    /** A staff meal (one person, or several sharing it): kitchen ticket and stock use, not a sale. */
    public function staffMeal(Request $r)
    {
        // staff_id: a POS screen opened before meals could be shared
        $o = StaffMealService::create($r->user(), (array) $r->input('staff_ids', $r->input('staff_id')), (array) $r->input('lines', []));
        $used = $o->mealShares->mapWithKeys(fn ($s) => [$s->user_id => StaffMealService::used($s->user_id)]);
        $who = $o->mealShares->count() === 1
            ? $o->eaterNames().' has ৳'.number_format(StaffMealService::today($o->mealShares[0]->user)['left']).' left today'
            : '৳'.number_format($o->mealShares[0]->amount, 2).' each from '.$o->eaterNames();

        return response()->json(['message' => 'Staff meal '.$o->number.' sent to the kitchen · '.$who, 'order' => $o, 'used' => $used]);
    }

    /** the cashier changes an open bill (a waiter's order before the KOT, more food, type, table, waiter, referral) */
    public function update(Request $r, PosOrder $order)
    {
        $o = PosService::updateOrder($order, $r->user(), $r->only('order_type', 'dining_table_id', 'customer_phone', 'customer_name', 'delivery_address', 'delivery_area', 'delivery_note', 'discount', 'lines', 'waiter_id', 'referral', 'referral_mode'));
        $msg = 'Bill '.$o->number.' updated';
        if ($r->boolean('send_kot') && ! $o->kot_sent) {
            $o = WaiterOrderService::sendKot($o, $r->user())->load('waiter', 'referrer');
            $msg .= ' · KOT sent to the kitchen';
        }

        return response()->json(['message' => $msg, 'order' => $o]);
    }

    public function pay(Request $r, PosOrder $order)
    {
        $o = PosService::pay($order, $r->user(), $r->input('payments', []));

        return response()->json(['message' => 'Paid '.$o->number, 'order' => $o, 'receipt' => route('pos.receipt', $o)]);
    }

    public function void(Request $r, PosOrder $order)
    {
        PosService::void($order, $r->user(), (string) $r->input('reason'));

        return $r->expectsJson() ? response()->json(['message' => 'Voided']) : back()->with('ok', 'Order voided');
    }

    public function orders(Request $r)
    {
        $u = $r->user();
        $q = PosOrder::with('cashier', 'location', 'payments.paymentMethod', 'lines.item', 'mealShares.user')->when(! $u->isGroupWide(), fn ($w) => $w->where('location_id', $u->location_id))->latest('id');

        return view('pos.orders', ['orders' => $q->paginate(40), 'shifts' => CashierShift::with('cashier', 'location')->when(! $u->isGroupWide(), fn ($w) => $w->where('location_id', $u->location_id))->latest('id')->limit(15)->get()]);
    }

    public function receipt(Request $r, PosOrder $order)
    {
        $u = $r->user();
        abort_unless($u->isGroupWide() || $order->location_id === $u->location_id || $order->cashier_id === $u->id, 403);

        return view('pos.receipt', ['o' => $order->load('lines.item', 'payments.paymentMethod', 'location', 'cashier', 'table'), 'tendered' => (float) $r->query('tendered', 0)]);
    }

    /** Buyer name, BIN and address on a paid bill's VAT tax invoice (Mushak-6.3), for a company that asks for a VAT challan. */
    public function buyer(Request $r, PosOrder $order)
    {
        $u = $r->user();
        abort_unless($u->isGroupWide() || $order->location_id === $u->location_id || $order->cashier_id === $u->id, 403);
        $data = $r->validate([
            'buyer_name' => 'nullable|string|max:120',
            'buyer_bin' => ['nullable', 'string', 'max:30', 'regex:/^[0-9][0-9\- ]{8,}$/'],
            'buyer_address' => 'nullable|string|max:190',
        ], ['buyer_bin.regex' => 'The BIN has only numbers (and a dash), like 000123456-0101.']);
        abort_unless($order->status === 'PAID', 422, 'Only a paid bill is a VAT invoice.');
        $old = $order->only('buyer_name', 'buyer_bin', 'buyer_address');
        $order->update(array_map(fn ($v) => $v === null ? null : trim($v), $data));
        Audit::log('pos.vat_buyer', $order, $old, $data);

        return redirect()->route('pos.receipt', $order);
    }

    /** Branch-wise kitchen display: branch staff see their own kitchen; head-office users pick a branch. */
    public function kds(Request $r)
    {
        $branches = $r->user()->isGroupWide() ? Location::where('type', 'BRANCH')->where('active', true)->orderBy('name')->get(['id', 'name']) : collect();
        $loc = $this->kdsLocation($r);

        return view('pos.kds', ['branches' => $branches, 'loc' => $loc ? Location::find($loc) : null]);
    }

    /** The kitchen this person may look at: their own branch, or (head office) the chosen one. */
    private function kdsLocation(Request $r): ?int
    {
        $u = $r->user();
        if (! $u->isGroupWide()) {
            return $u->location_id;
        }
        $want = (int) $r->input('location', session('kds_location', 0));
        $ok = $want && Location::where('id', $want)->where('type', 'BRANCH')->exists();
        $loc = $ok ? $want : (Location::where('type', 'BRANCH')->where('active', true)->orderBy('name')->value('id') ?: $u->location_id);
        session(['kds_location' => $loc]);

        return $loc;
    }

    public function kdsFeed(Request $r)
    {
        $loc = $this->kdsLocation($r);

        return PosOrder::with(['lines' => fn ($q) => $q->where('kot_status', 'NEW')->with('item'), 'table', 'rider', 'mealShares.user'])->where('location_id', $loc)->whereIn('status', ['OPEN', 'PAID', 'STAFF'])
            ->where('created_at', '>=', now()->subHours(12))->whereHas('lines', fn ($q) => $q->where('kot_status', 'NEW'))->orderBy('id')->get()
            ->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'type' => $o->order_type, 'table' => $o->table?->name, 'staff' => $o->eaterNames() ?: null,
                'delivery' => $o->delivery_status ? trim(($o->customer_name ?: $o->customer_phone).' · '.($o->delivery_area ?: '')) : null, 'rider' => $o->rider?->name, 'online' => $o->source === 'ONLINE', 'qr' => $o->source === 'QR', 'age' => (int) $o->created_at->diffInMinutes(now()), 'at' => $o->created_at->format('h:i A'),
                'lines' => $o->lines->map(fn ($l) => ['id' => $l->id, 'name' => $l->item?->name, 'name_bn' => $l->item?->name_bn, 'qty' => (float) $l->qty, 'note' => $l->note])->values()])->values();
    }

    public function ready(Request $r, PosOrderLine $line)
    {
        abort_unless($this->canKitchen($r, $line->order), 403);
        $line->update(['kot_status' => 'READY']);
        DeliveryService::kitchenReady($line->order);
        TableWaiterService::foodReady($line->order);

        return ['ok' => true];
    }

    /** A waiter took this order in the app: the cashier sends it to the kitchen. */
    public function sendKot(Request $r, PosOrder $order)
    {
        $o = WaiterOrderService::sendKot($order, $r->user());

        return ['ok' => true, 'order' => $o->load('waiter'), 'message' => 'KOT sent to the kitchen'];
    }

    /**
     * Kitchen ticket (KOT) to print: the items not printed yet (a running table prints only what was added),
     * or every kitchen item with ?all=1 (reprint). Opened in a hidden frame by the POS; it prints itself.
     */
    public function kotTicket(Request $r, PosOrder $order)
    {
        abort_unless($this->canKitchen($r, $order), 403);
        $all = $r->boolean('all');
        $lines = $order->lines()->with('item')->where('kot_status', '!=', 'HOLD')->when(! $all, fn ($q) => $q->whereNull('kot_printed_at'))->orderBy('id')->get();
        $addOn = ! $all && $order->lines()->whereNotNull('kot_printed_at')->exists();
        if ($lines->isNotEmpty()) {
            $order->lines()->whereIn('id', $lines->pluck('id'))->whereNull('kot_printed_at')->update(['kot_printed_at' => now()]);
        }

        return view('pos.kot', ['o' => $order->load('table', 'waiter', 'location', 'cashier', 'mealShares.user'), 'lines' => $lines, 'addOn' => $addOn, 'reprint' => $all, 'by' => $r->user()]);
    }

    /** "All ready": every waiting item of one order. */
    public function orderReady(Request $r, PosOrder $order)
    {
        abort_unless($this->canKitchen($r, $order), 403);
        $order->lines()->where('kot_status', 'NEW')->update(['kot_status' => 'READY']);
        DeliveryService::kitchenReady($order->fresh());
        TableWaiterService::foodReady($order);

        return ['ok' => true];
    }

    private function canKitchen(Request $r, PosOrder $o): bool
    {
        $u = $r->user();

        return $u->isGroupWide() || (int) $u->location_id === (int) $o->location_id;
    }

    public function summary(Request $r)
    {
        $u = $r->user();
        $date = $r->input('date', today()->toDateString());
        $locs = $u->isGroupWide() ? Location::where('type', 'BRANCH')->get() : Location::where('id', $u->location_id)->get();
        $rows = $locs->map(fn ($l) => ['location' => $l, 's' => PosService::daySummary($l->id, $date)]);

        return view('pos.summary', compact('rows', 'date'));
    }
}
