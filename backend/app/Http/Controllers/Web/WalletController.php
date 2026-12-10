<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\BizException;
use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\ProfitShareRule;
use App\Models\Role;
use App\Models\StaffWalletEntry;
use App\Models\WalletWithdrawal;
use App\Services\Audit;
use App\Services\WalletService;
use Illuminate\Http\Request;

/** My wallet (profit share), withdrawal requests for accounts, and the profit share rules. */
class WalletController extends Controller
{
    public function me(Request $r)
    {
        $u = $r->user();

        return view('wallet.me', [
            'u' => $u, 'meal' => \App\Services\StaffMealService::today($u), 'balance' => WalletService::balance($u), 'pending' => WalletService::pending($u),
            'entries' => StaffWalletEntry::where('user_id', $u->id)->latest('id')->limit(100)->get(),
            'requests' => WalletWithdrawal::where('user_id', $u->id)->latest('id')->limit(30)->get(),
            'methods' => WalletService::methods(), 'min' => (float) \App\Support\Features::setting('wallet.min_withdraw', 200),
        ]);
    }

    public function request(Request $r)
    {
        $r->validate(['amount' => 'required|numeric|min:1', 'method' => 'required']);
        $w = WalletService::requestWithdrawal($r->user(), (float) $r->amount, (string) $r->input('method'), $r->input('account_no'), $r->input('note'));

        return back()->with('ok', 'Withdrawal '.$w->number.' sent to accounts');
    }

    public function cancel(Request $r, WalletWithdrawal $withdrawal)
    {
        abort_unless($withdrawal->user_id === $r->user()->id, 403);
        WalletService::reject($withdrawal, $r->user(), 'Cancelled by me');

        return back()->with('ok', 'Cancelled');
    }

    /** Profile: where my wallet money is sent. */
    public function payout(Request $r)
    {
        $r->validate(['payout_bkash' => 'nullable|regex:/^01[0-9]{9}$/', 'payout_nagad' => 'nullable|regex:/^01[0-9]{9}$/', 'payout_bank' => 'nullable|max:190']);
        $r->user()->update($r->only('payout_bkash', 'payout_nagad', 'payout_bank'));
        Audit::log('profile.payout', $r->user());

        return back()->with('ok', 'Payout accounts saved');
    }

    // ---------- accounts ----------
    public function withdrawals(Request $r)
    {
        abort_unless($r->user()->hasPerm('acc.manage'), 403);
        $status = $r->input('status', 'PENDING');

        return view('wallet.withdrawals', [
            'items' => WalletWithdrawal::with('user.location', 'decider', 'moneyAccount')->when($status !== 'ALL', fn ($q) => $q->where('status', $status))->latest('id')->limit(200)->get(),
            'status' => $status, 'accounts' => MoneyAccount::where('active', true)->orderBy('name')->get(), 'methods' => WalletService::methods(),
        ]);
    }

    public function decide(Request $r, WalletWithdrawal $withdrawal)
    {
        if ($r->input('decision') === 'pay') {
            WalletService::pay($withdrawal, $r->user(), (int) $r->input('money_account_id'), $r->input('reference'));

            return back()->with('ok', $withdrawal->number.' paid');
        }
        if (! $r->filled('reason')) {
            throw new BizException('Give a reason.');
        }
        WalletService::reject($withdrawal, $r->user(), (string) $r->input('reason'));

        return back()->with('ok', $withdrawal->number.' rejected');
    }

    // ---------- profit share rules ----------
    public function rules(Request $r)
    {
        abort_unless($r->user()->is_super_admin || $r->user()->is_company_admin || $r->user()->hasPerm('acc.manage'), 403);

        return view('wallet.rules', [
            'rules' => ProfitShareRule::with('item', 'location')->orderBy('item_id')->get(),
            'items' => Item::where('type', 'MENU')->where('active', true)->orderBy('name')->get(['id', 'name', 'name_bn', 'sale_price']),
            'branches' => Location::where('type', 'BRANCH')->orderBy('name')->pluck('name', 'id'),
            'roles' => Role::orderBy('name')->pluck('name', 'key'),
            'paid' => StaffWalletEntry::where('type', 'SHARE')->where('created_at', '>=', now()->startOfMonth())->sum('amount'),
        ]);
    }

    public function saveRule(Request $r)
    {
        abort_unless($r->user()->is_super_admin || $r->user()->is_company_admin || $r->user()->hasPerm('acc.manage'), 403);
        $r->validate(['item_id' => 'required|exists:items,id', 'waiter_amount' => 'nullable|numeric|min:0']);
        $roles = [];
        foreach ((array) $r->input('roles', []) as $row) {
            if (! empty($row['role']) && (float) ($row['amount'] ?? 0) > 0) {
                $roles[$row['role']] = round((float) $row['amount'], 2);
            }
        }
        if (! (float) $r->waiter_amount && ! $roles) {
            throw new BizException('Give an amount to the waiter or to at least one role.');
        }
        $data = ['item_id' => (int) $r->item_id, 'location_id' => $r->location_id ?: null, 'waiter_amount' => round((float) $r->waiter_amount, 2), 'role_amounts' => $roles, 'active' => true];
        $rule = $r->filled('id') ? tap(ProfitShareRule::findOrFail($r->id))->update($data)
            : ProfitShareRule::updateOrCreate(['item_id' => $data['item_id'], 'location_id' => $data['location_id']], $data);
        Audit::log('profit_share.rule', $rule, null, $data);

        return back()->with('ok', 'Profit share saved for '.$rule->item->name);
    }

    public function toggleRule(Request $r, ProfitShareRule $rule)
    {
        abort_unless($r->user()->is_super_admin || $r->user()->is_company_admin || $r->user()->hasPerm('acc.manage'), 403);
        $rule->update(['active' => ! $rule->active]);

        return back()->with('ok', 'Updated');
    }
}
