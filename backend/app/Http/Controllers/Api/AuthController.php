<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\User;
use App\Services\Audit;
use App\Services\DashboardService;
use App\Support\Features;
use App\Support\P;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $r)
    {
        $r->validate(['login' => 'required|string', 'password' => 'required|string']);
        [$u, $demo] = \App\Support\DemoDb::login((string) $r->login, (string) $r->password, $r->boolean('demo')) ?? [null, false];
        if (! $u) {
            return response()->json(['message' => 'Wrong employee ID / mobile number or password.'], 422);
        }
        if ($u->status !== 'ACTIVE') {
            return response()->json(['message' => 'Your account is not active.'], 422);
        }
        $device = $r->input('device_id');
        if ((int) Features::setting('attendance.device_binding', 0) && $device && $u->device_id && $u->device_id !== $device) {
            return response()->json(['message' => 'This phone is not registered for you. Ask HR to reset your device.'], 422);
        }
        if ($device && ! $u->device_id) {
            $u->update(['device_id' => $device]);
        }
        $token = \App\Support\DemoDb::token($u->createToken($r->input('device_name', 'mobile'))->plainTextToken);
        auth()->setUser($u);
        Audit::log('auth.login', $u, null, ['device' => $device] + ($demo ? ['database' => 'demo'] : []));

        return ['token' => $token, 'user' => P::me($u) + ['demo' => $demo]];
    }

    public function logout(Request $r)
    {
        $r->user()->currentAccessToken()?->delete();

        return ['ok' => true];
    }

    public function me(Request $r)
    {
        return P::me($r->user()) + self::switchInfo($r) + ['demo' => \App\Support\DemoDb::active()];
    }

    /** when this app token was made by the Super Admin's "switch account", say who switched */
    public static function switchInfo(Request $r): array
    {
        $t = $r->user()?->currentAccessToken();
        $name = $t instanceof \Laravel\Sanctum\PersonalAccessToken ? (string) $t->name : '';
        if (! str_starts_with($name, \App\Services\AccountSwitch::TOKEN_PREFIX)) {
            return ['switched_by' => null];
        }
        $admin = User::on(\App\Support\DemoDb::prod())->find((int) substr($name, strlen(\App\Services\AccountSwitch::TOKEN_PREFIX)));

        return ['switched_by' => $admin ? ['id' => $admin->id, 'name' => $admin->name, 'employee_code' => $admin->employee_code] : null];
    }

    /** Super Admin: the accounts they can switch into (key demo accounts first) */
    public function switchAccounts(Request $r)
    {
        abort_unless($r->user()->is_super_admin && ! \App\Support\DemoDb::active(), 403, 'Super Admin only.');
        if ($r->input('db') === 'demo') {
            abort_unless(\App\Support\DemoDb::ready(), 422, 'The demo database is not built yet (Super Admin → Demo & production on the web).');
            \App\Support\DemoDb::use(true);
        }

        return \App\Services\AccountSwitch::accounts((string) $r->input('q'))->map(fn ($u) => \App\Services\AccountSwitch::row($u));
    }

    /** Super Admin: a token for another account; the app keeps the admin's own token to come back */
    public function switchTo(Request $r, int $user)
    {
        $admin = $r->user();
        abort_unless($admin->is_super_admin && ! \App\Support\DemoDb::active(), 403, 'Super Admin only.');
        $demo = $r->input('db') === 'demo';
        if ($demo) {
            abort_unless(\App\Support\DemoDb::ready(), 422, 'The demo database is not built yet.');
            \App\Support\DemoDb::use(true);
        }
        $target = User::findOrFail($user);
        abort_unless(\App\Services\AccountSwitch::allowed($admin, $target, $demo), 403, 'Only the Super Admin can switch, and only into another active, non-Super-Admin account.');
        $token = \App\Support\DemoDb::token($target->createToken(\App\Services\AccountSwitch::TOKEN_PREFIX.$admin->id)->plainTextToken);
        Audit::log('auth.switch', $target, null, ['by' => $admin->employee_code, 'via' => 'app'] + ($demo ? ['database' => 'demo'] : []));

        return ['token' => $token, 'user' => P::me($target) + ['demo' => $demo, 'switched_by' => ['id' => $admin->id, 'name' => $admin->name, 'employee_code' => $admin->employee_code]]];
    }

    public function language(Request $r)
    {
        $r->validate(['language' => 'required|in:en,bn']);
        $r->user()->update(['language' => $r->language]);

        return ['ok' => true];
    }

    public function home(Request $r)
    {
        $h = DashboardService::home($r->user());
        $h['tasks'] = $h['tasks']->map(fn ($t) => P::task($t))->values();

        return $h;
    }

    public function notifications(Request $r)
    {
        return AppNotification::where('user_id', $r->user()->id)->latest('id')->limit(60)->get()
            ->map(fn ($n) => ['id' => $n->id, 'type' => $n->type, 'title' => $n->title, 'body' => $n->body, 'read' => (bool) $n->read_at, 'at' => $n->created_at->format('d M, h:i A'), 'ago' => $n->created_at->diffForHumans()]);
    }

    public function readAll(Request $r)
    {
        AppNotification::where('user_id', $r->user()->id)->whereNull('read_at')->update(['read_at' => now()]);

        return ['ok' => true];
    }

    public function dashboard(Request $r)
    {
        abort_unless($r->user()->hasPerm('reports.management'), 403);

        return DashboardService::management($r->user());
    }
}
