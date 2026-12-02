<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function form()
    {
        return Auth::check() ? redirect('/') : view('auth.login');
    }

    public function login(Request $r)
    {
        $r->validate(['login' => 'required', 'password' => 'required']);
        // production or demo database (demo mode, forced roles, the "Demo" tick)
        [$u, $demo] = \App\Support\DemoDb::login((string) $r->login, (string) $r->password, $r->boolean('demo')) ?? [null, false];
        if (! $u) {
            return back()->withInput()->withErrors(['login' => $r->input('mode') === 'phone' ? 'Wrong mobile number or password.' : 'Wrong employee ID / mobile number or password.']);
        }
        if ($u->status !== 'ACTIVE') {
            \App\Support\DemoDb::use(false);

            return back()->withInput()->withErrors(['login' => 'Your account is not active.']);
        }
        Auth::login($u, ! $demo);
        $r->session()->regenerate();
        $r->session()->put('lang', $u->language);
        $demo ? $r->session()->put('db', 'demo') : $r->session()->forget('db');
        Audit::log('auth.login.web', $u, null, $demo ? ['database' => 'demo'] : null);
        $to = redirect()->intended('/');

        return $demo ? $to->with('ok', __('Demo mode: you are working in the demo database. Nothing here touches the real data.')) : $to;
    }

    public function logout(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/login');
    }

    public function lang(Request $r, string $lang)
    {
        if (in_array($lang, ['en', 'bn'])) {
            $r->session()->put('lang', $lang);
            $r->user()?->update(['language' => $lang]);
        }

        return back();
    }
}
