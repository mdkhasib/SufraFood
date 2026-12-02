<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountSwitch;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SwitchController extends Controller
{
    /** Super Admin → work as another account (to test it), keeping the way back in the session */
    public function to(Request $r, User $user)
    {
        $admin = $r->user();
        abort_unless(AccountSwitch::allowed($admin, $user), 403, 'Only the Super Admin can switch, and only into another active, non-Super-Admin account.');
        Audit::log('auth.switch', $user, null, ['by' => $admin->employee_code]);
        Auth::login($user);
        $r->session()->regenerate();
        $r->session()->put('switched_from', $admin->id);
        $r->session()->put('lang', $user->language);

        return redirect('/')->with('ok', __('You are now using :name (:code). Use “Back to Super Admin” at the top to return.', ['name' => $user->name, 'code' => $user->employee_code]));
    }

    /** Super Admin → a demo account, working in the demo database */
    public function toDemo(Request $r, int $user)
    {
        $admin = $r->user();
        abort_unless($admin->is_super_admin && ! \App\Support\DemoDb::active(), 403);
        abort_unless(\App\Support\DemoDb::ready(), 422, 'Build the demo database first.');
        \App\Support\DemoDb::use(true);
        $target = User::findOrFail($user);
        abort_unless(AccountSwitch::allowed($admin, $target, true), 403);
        Audit::log('auth.switch', $target, null, ['by' => $admin->employee_code, 'database' => 'demo']);
        Auth::login($target);
        $r->session()->regenerate();
        $r->session()->put('switched_from', $admin->id);
        $r->session()->put('db', 'demo');
        $r->session()->put('lang', $target->language);

        return redirect('/')->with('ok', __('Demo database: you are now using :name (:code). Use “Back to Super Admin” at the top to return.', ['name' => $target->name, 'code' => $target->employee_code]));
    }

    public function back(Request $r)
    {
        $from = $r->user();
        \App\Support\DemoDb::use(false); // the Super Admin lives in production
        $admin = User::find($r->session()->get('switched_from'));
        abort_unless($admin && $admin->is_super_admin && $admin->status === 'ACTIVE', 403);
        Auth::login($admin);
        $r->session()->regenerate();
        $r->session()->forget(['switched_from', 'db']);
        $r->session()->put('lang', $admin->language);
        Audit::log('auth.switch_back', null, null, ['from' => $from?->employee_code]);

        return redirect()->route('profile')->with('ok', __('Back to the Super Admin account.'));
    }
}
