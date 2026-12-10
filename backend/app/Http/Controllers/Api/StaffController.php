<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BizException;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Item;
use App\Models\Roster;
use App\Models\ShiftSwap;
use App\Models\StaffWalletEntry;
use App\Models\User;
use App\Models\WalletWithdrawal;
use App\Services\FaceService;
use App\Services\ShiftSwapService;
use App\Services\WaiterOrderService;
use App\Services\WalletService;
use App\Support\AttendanceRules;
use App\Support\Brand;
use App\Support\P;
use Illuminate\Http\Request;

/** Mobile app: waiter orders, my wallet, shift swaps, face attendance. */
class StaffController extends Controller
{
    // ---------- waiter ----------
    public function waiterBoard(Request $r)
    {
        return ['tables' => WaiterOrderService::board($r->user()), 'direct_kot' => (bool) (int) \App\Support\Features::setting('pos.waiter_direct_kot', 0)];
    }

    public function menu()
    {
        return Item::where('type', 'MENU')->where('active', true)->orderBy('category')->orderBy('name')->get(['id', 'name', 'name_bn', 'category', 'sale_price', 'image'])
            ->map(fn ($i) => ['id' => $i->id, 'name' => $i->name, 'name_bn' => $i->name_bn, 'category' => $i->category ?: 'Menu', 'price' => (float) $i->sale_price, 'img' => $i->imageUrl()]);
    }

    public function waiterOrder(Request $r)
    {
        $r->validate(['table_id' => 'required|exists:dining_tables,id', 'lines' => 'required|array|min:1']);
        $o = WaiterOrderService::place($r->user(), DiningTable::findOrFail($r->table_id), (array) $r->lines, $r->input('note'), null, $r->input('referral'), $r->input('referral_mode'));

        return ['message' => $o->kot_sent ? 'Sent to the kitchen' : 'Sent to the cashier — they send the KOT', 'number' => $o->number, 'tables' => WaiterOrderService::board($r->user())];
    }

    /** waiter app: whose card is this (scanned QR or typed mobile)? */
    public function referral(Request $r)
    {
        $m = \App\Services\MemberService::referrer((string) $r->input('code'));

        return $m ? ['ok' => true, 'phone' => $m->phone, 'name' => $m->name, 'type' => \App\Services\MemberService::typeName($m->member_type), 'member_type' => $m->member_type,
            'self' => ['discount' => \App\Services\MemberService::discountFor($m->member_type, null, 'SELF'), 'commission' => \App\Services\MemberService::percentFor($m->member_type, null, 'SELF')],
            'guest' => ['discount' => \App\Services\MemberService::discountFor($m->member_type, null, 'GUEST'), 'commission' => \App\Services\MemberService::percentFor($m->member_type, null, 'GUEST')]]
            : response()->json(['ok' => false, 'message' => 'This card / number is not a member.'], 404);
    }

    /** a member's (owner, partner, vendor, premium) own page: card, commission and referral bills */
    public function member(Request $r)
    {
        $u = $r->user();
        abort_unless($u->member_type, 404, 'You are not a member.');

        return ['name' => $u->name, 'phone' => $u->phone, 'code' => $u->employee_code, 'type' => \App\Services\MemberService::typeName($u->member_type),
            'card' => \App\Services\MemberService::card($u), 'balance' => WalletService::balance($u), 'pending' => WalletService::pending($u),
            'totals' => \App\Services\MemberService::totals($u), 'sales' => \App\Services\MemberService::sales($u, 60)];
    }

    // ---------- wallet ----------
    public function wallet(Request $r)
    {
        $u = $r->user();

        return [
            'meal' => \App\Services\StaffMealService::today($u),
            'balance' => WalletService::balance($u), 'pending' => WalletService::pending($u), 'min' => (float) \App\Support\Features::setting('wallet.min_withdraw', 200),
            'methods' => collect(WalletService::methods())->map(fn ($v, $k) => ['key' => $k, 'label' => $v])->values(),
            'payout' => ['bkash' => $u->payout_bkash, 'nagad' => $u->payout_nagad, 'bank' => $u->payout_bank],
            'entries' => StaffWalletEntry::where('user_id', $u->id)->latest('id')->limit(60)->get()->map(fn ($e) => ['amount' => $e->amount, 'type' => $e->type, 'note' => $e->note, 'at' => $e->created_at->format('d M, h:i A')]),
            'withdrawals' => WalletWithdrawal::where('user_id', $u->id)->latest('id')->limit(20)->get()->map(fn ($w) => ['id' => $w->id, 'number' => $w->number, 'amount' => $w->amount, 'method' => $w->method, 'account_no' => $w->account_no, 'status' => $w->status, 'reference' => $w->reference, 'at' => $w->created_at->format('d M, h:i A')]),
        ];
    }

    public function withdraw(Request $r)
    {
        $r->validate(['amount' => 'required|numeric|min:1', 'method' => 'required']);
        $w = WalletService::requestWithdrawal($r->user(), (float) $r->amount, (string) $r->input('method'), $r->input('account_no'), $r->input('note'));

        return ['message' => 'Withdrawal '.$w->number.' sent to accounts'] + $this->wallet($r);
    }

    public function payout(Request $r)
    {
        $r->validate(['payout_bkash' => 'nullable|regex:/^01[0-9]{9}$/', 'payout_nagad' => 'nullable|regex:/^01[0-9]{9}$/', 'payout_bank' => 'nullable|max:190']);
        $r->user()->update($r->only('payout_bkash', 'payout_nagad', 'payout_bank'));

        return ['message' => 'Saved'];
    }

    // ---------- shift swaps ----------
    public function swaps(Request $r)
    {
        $u = $r->user();
        $all = ShiftSwap::with('requester', 'target')->latest('id')->limit(100)->get();
        $row = fn ($s) => ['id' => $s->id, 'date' => $s->date->format('D d M'), 'status' => $s->status, 'reason' => $s->reason,
            'requester' => $s->requester?->name, 'target' => $s->target?->name, 'mine' => $s->requester_id === $u->id, 'to_me' => $s->target_id === $u->id];

        return [
            'mine' => $all->filter(fn ($s) => in_array($u->id, [$s->requester_id, $s->target_id]))->map($row)->values(),
            'to_approve' => $all->filter(fn ($s) => $s->status === 'PENDING_MANAGER' && ShiftSwapService::canDecide($s, $u))->map($row)->values(),
            'my_days' => Roster::with('shift')->where('user_id', $u->id)->whereBetween('date', [today(), today()->addDays(21)])->orderBy('date')->get()
                ->map(fn ($x) => ['date' => $x->date->toDateString(), 'label' => $x->date->format('D d M').' · '.ShiftSwapService::label($x)]),
            'colleagues' => User::where('status', 'ACTIVE')->where('location_id', $u->location_id)->where('id', '!=', $u->id)->orderBy('name')->get(['id', 'name']),
        ];
    }

    public function swapRequest(Request $r)
    {
        $r->validate(['target_id' => 'required|exists:users,id', 'date' => 'required|date']);
        ShiftSwapService::request($r->user(), User::findOrFail($r->target_id), $r->date, $r->input('reason'));

        return ['message' => 'Asked — your colleague agrees first, then the manager'] + $this->swaps($r);
    }

    public function swapAct(Request $r, ShiftSwap $swap, string $action)
    {
        match ($action) {
            'accept' => ShiftSwapService::respond($swap, $r->user(), true),
            'decline' => ShiftSwapService::respond($swap, $r->user(), false),
            'approve' => ShiftSwapService::decide($swap, $r->user(), true, $r->input('note')),
            'reject' => ShiftSwapService::decide($swap, $r->user(), false, $r->input('note')),
            'cancel' => ShiftSwapService::cancel($swap, $r->user()),
            default => throw new BizException('Unknown action.'),
        };

        return ['message' => 'Done'] + $this->swaps($r);
    }

    // ---------- face attendance ----------
    /** Branch phone: staff of this branch with their face status and today's attendance. */
    public function faceStaff(Request $r)
    {
        $u = $r->user();
        if (! AttendanceRules::isKiosk($u) && ! $u->hasPerm('attendance.team_view')) {
            throw new BizException('Face attendance is not set up for your role.');
        }
        $people = User::with('role')->where('status', 'ACTIVE')->where('is_super_admin', false)->where('location_id', $u->location_id)->orderBy('name')->get();
        $att = \App\Models\Attendance::whereDate('date', today())->whereIn('user_id', $people->pluck('id'))->get()->keyBy('user_id');

        return [
            'kiosk' => AttendanceRules::isKiosk($u), 'min_score' => AttendanceRules::minScore(),
            'staff' => $people->map(fn ($p) => P::userBrief($p) + ['face_status' => $p->face_status, 'photo' => $p->photo ? Brand::fileUrl($p->photo) : null,
                'method' => AttendanceRules::method($p), 'in' => $att->get($p->id)?->check_in_at?->format('h:i A'), 'out' => $att->get($p->id)?->check_out_at?->format('h:i A')])->values(),
        ];
    }

    public function faceEnrol(Request $r)
    {
        $r->validate(['photo' => 'required|image|max:6144', 'signature' => 'required']);
        $who = $r->filled('user_id') ? User::findOrFail($r->user_id) : $r->user();
        $u = FaceService::enrol($r->user(), $who, $r->file('photo'), $r->input('signature'));

        return ['message' => $u->face_status === 'VERIFIED' ? 'Face photo saved and approved' : 'Face photo saved — the manager checks it', 'face_status' => $u->face_status];
    }

    public function facePunch(Request $r)
    {
        $r->validate(['signature' => 'required', 'lat' => 'required|numeric', 'lng' => 'required|numeric', 'photo' => 'nullable|image|max:6144']);
        [$att, $who, $action, $score] = FaceService::punch($r->user(), $r->input('signature'), $r->filled('user_id') ? (int) $r->user_id : null,
            (float) $r->lat, (float) $r->lng, $r->filled('accuracy') ? (float) $r->accuracy : null, $r->file('photo'));

        return ['message' => $who->name.($action === 'in' ? ' checked in'.($att->status === 'LATE' ? ' · late '.$att->late_minutes.' min' : ' · on time') : ' checked out'),
            'action' => $action, 'name' => $who->name, 'score' => $score, 'time' => now()->format('h:i A')];
    }

    public function facePending(Request $r)
    {
        abort_unless($r->user()->hasPerm('attendance.team_view'), 403);

        return User::where('face_status', 'PENDING')->whereNotNull('photo')->when(! $r->user()->isGroupWide(), fn ($q) => $q->where('location_id', $r->user()->location_id))->get()
            ->map(fn ($p) => P::userBrief($p) + ['photo' => Brand::fileUrl($p->photo)])->values();
    }

    public function faceVerify(Request $r, User $user)
    {
        FaceService::verify($r->user(), $user, $r->boolean('approve'));

        return ['message' => $r->boolean('approve') ? 'Approved' : 'Rejected'];
    }
}
