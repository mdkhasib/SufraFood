<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\CommissionRule;
use App\Models\Item;
use App\Models\User;
use App\Services\Audit;
use App\Services\MemberService;
use App\Services\WalletService;
use App\Support\SheetReader;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/** Owners, partners, vendors and premium members: list, add, Excel import, QR cards, commission rates; and their own page. */
class MemberController extends Controller
{
    public function index(Request $r)
    {
        $q = User::whereNotNull('member_type')
            ->when($r->filled('type'), fn ($w) => $w->where('member_type', $r->type))
            ->when($r->filled('q'), fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', '%'.$r->q.'%')->orWhere('phone', 'like', '%'.$r->q.'%')->orWhere('employee_code', 'like', '%'.$r->q.'%')))
            ->orderBy('member_type')->orderBy('name');
        $list = $q->paginate(100)->withQueryString();
        $ids = $list->pluck('id');
        $earned = \App\Models\StaffWalletEntry::whereIn('user_id', $ids)->where('type', 'COMMISSION')->selectRaw('user_id, sum(amount) s')->groupBy('user_id')->pluck('s', 'user_id');
        $balance = \App\Models\StaffWalletEntry::whereIn('user_id', $ids)->selectRaw('user_id, sum(amount) s')->groupBy('user_id')->pluck('s', 'user_id');

        return view('members.index', ['list' => $list, 'types' => MemberService::types(), 'earned' => $earned, 'balance' => $balance,
            'counts' => User::whereNotNull('member_type')->selectRaw('member_type, count(*) n')->groupBy('member_type')->pluck('n', 'member_type')]);
    }

    public function store(Request $r)
    {
        $r->validate(['name' => 'required|string|max:120', 'mobile' => 'required|string', 'type' => 'required|string']);
        [$u, $new] = MemberService::upsert($r->only('name', 'mobile', 'email', 'type'), $r->user());

        return back()->with('ok', $new ? $u->name.' added ('.$u->employee_code.'). First password: '.(\App\Support\Features::setting('members.password', 'LAST6') === 'MOBILE' ? 'their mobile number' : 'the last 6 digits of their mobile number').'.' : $u->name.' is now a '.MemberService::typeName($u->member_type).'.');
    }

    public function import(Request $r)
    {
        $r->validate(['file' => 'required|file|max:5120', 'type' => 'required|string']);
        $f = $r->file('file');
        if (! in_array(strtolower($f->getClientOriginalExtension()), ['xlsx', 'csv', 'txt'])) {
            return back()->with('error', 'Upload an Excel (.xlsx) or .csv file.');
        }
        $rows = SheetReader::read($f->getRealPath(), $f->getClientOriginalName());
        if (! $rows) {
            return back()->with('error', 'The file has no rows. Put the name in the first column and the mobile number in the second.');
        }
        $res = MemberService::import($rows, (string) $r->type, $r->user());
        Audit::log('members.import', null, null, ['added' => $res['added'], 'updated' => $res['updated'], 'errors' => count($res['errors'])]);

        return back()->with($res['errors'] ? 'error' : 'ok', $res['added'].' added, '.$res['updated'].' updated'.($res['errors'] ? ' · '.count($res['errors']).' row(s) skipped: '.implode(' | ', array_slice($res['errors'], 0, 8)) : '').'.');
    }

    /** a ready-to-fill Excel-friendly CSV */
    public function template()
    {
        $csv = "\xEF\xBB\xBFname,mobile\nAbdul Karim,01711000001\nRahima Begum,01811000002\n";

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename=members-template.csv']);
    }

    public function update(Request $r, User $member)
    {
        abort_unless($member->member_type, 404);
        match ($r->input('do')) {
            'type' => $member->update(['member_type' => $r->input('type')]),
            'remove' => $member->account_type === 'MEMBER' ? $member->update(['status' => $member->status === 'ACTIVE' ? 'INACTIVE' : 'ACTIVE']) : $member->update(['member_type' => null]),
            'password' => $member->update(['password' => Hash::make(MemberService::firstPassword($member->phone))]),
            default => abort(422),
        };
        Audit::log('members.'.$r->input('do'), $member);

        return back()->with('ok', 'Saved');
    }

    /** printable referral cards with the QR of the mobile number */
    public function cards(Request $r)
    {
        $ids = array_filter(array_map('intval', (array) $r->input('ids', [])));
        $list = User::whereNotNull('member_type')->where('status', 'ACTIVE')
            ->when($ids, fn ($q) => $q->whereIn('id', $ids), fn ($q) => $q->when($r->filled('type'), fn ($w) => $w->where('member_type', $r->type)))
            ->orderBy('member_type')->orderBy('name')->limit(1000)->get();

        return view('members.cards', ['list' => $list, 'types' => MemberService::types()]);
    }

    public function rules()
    {
        $cats = Item::where('type', 'MENU')->whereNotNull('category')->distinct()->orderBy('category')->pluck('category');

        return view('members.rules', ['types' => MemberService::types(), 'cats' => $cats, 'rules' => CommissionRule::all()]);
    }

    /**
     * r[TYPE][SELF|GUEST][_all|category][d] = discount %, [c] = commission %.
     * Both empty = that category uses the all-food rate of the same row group.
     */
    public function saveRules(Request $r)
    {
        $n = 0;
        // nobody can save a rate above the company caps (Company settings → Members & referral commission)
        $maxD = MemberService::maxDiscount();
        $maxC = MemberService::maxCommission();
        $bad = [];
        foreach ((array) $r->input('r', []) as $type => $modes) {
            foreach ((array) $modes as $mode => $cats) {
                foreach ((array) $cats as $cat => $v) {
                    $label = (MemberService::types()[$type] ?? $type).' · '.($mode === 'SELF' ? 'self' : 'guests').' · '.($cat === '_all' ? 'all food' : $cat);
                    if ((float) ($v['d'] ?? 0) > $maxD + 0.001) {
                        $bad[] = $label.': discount '.(float) $v['d'].'% (max '.$maxD.'%)';
                    }
                    if ((float) ($v['c'] ?? 0) > $maxC + 0.001) {
                        $bad[] = $label.': commission '.(float) $v['c'].'% (max '.$maxC.'%)';
                    }
                }
            }
        }
        if ($bad) {
            return back()->withInput()->with('error', 'Not saved — above the company limit: '.implode('; ', array_slice($bad, 0, 6)).(count($bad) > 6 ? ' …' : '').'. Change the limit in Company settings first if it is right.');
        }
        foreach ((array) $r->input('r', []) as $type => $modes) {
            if (! isset(MemberService::types()[$type])) {
                continue;
            }
            foreach ((array) $modes as $mode => $cats) {
                $mode = MemberService::mode($mode);
                foreach ((array) $cats as $cat => $v) {
                    $cat = $cat === '_all' ? null : (string) $cat;
                    $d = trim((string) ($v['d'] ?? ''));
                    $c = trim((string) ($v['c'] ?? ''));
                    $q = CommissionRule::where('member_type', $type)->where('category', $cat)->where('applies_to', $mode);
                    if ($d === '' && $c === '') {
                        $q->delete();

                        continue;
                    }
                    CommissionRule::updateOrCreate(['member_type' => $type, 'category' => $cat, 'applies_to' => $mode],
                        ['discount_percent' => max(0, min(100, (float) $d)), 'percent' => max(0, min(100, (float) $c)), 'active' => true]);
                    $n++;
                }
            }
        }
        MemberService::flush();
        Audit::log('members.rules', null, null, ['rates' => $n]);

        return back()->with('ok', 'Discount & commission rates saved.');
    }

    /** the member's own page (also for staff who are members) */
    public function mine(Request $r)
    {
        $u = $r->user();
        abort_unless($u->member_type, 404);

        return view('members.mine', ['u' => $u, 'sales' => MemberService::sales($u), 'tot' => MemberService::totals($u), 'balance' => WalletService::balance($u),
            'pending' => WalletService::pending($u), 'typeName' => MemberService::typeName($u->member_type), 'qr' => MemberService::card($u)]);
    }

    /** POS: who is this referral number? */
    public function lookup(Request $r)
    {
        $m = MemberService::referrer((string) $r->input('phone'));

        return $m ? ['ok' => true, 'id' => $m->id, 'name' => $m->name, 'phone' => $m->phone, 'type' => MemberService::typeName($m->member_type), 'member_type' => $m->member_type]
            : response()->json(['ok' => false, 'message' => 'No member with this number.'], 404);
    }
}
