<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Services\Audit;
use App\Support\DemoDb;
use Illuminate\Http\Request;

/** Super Admin → Demo & production: the demo database, the demo-mode switch and the roles forced to demo. */
class DemoDbController extends Controller
{
    public function index()
    {
        abort_if(DemoDb::active(), 403);

        return view('super.demo-db', [
            'st' => DemoDb::status(),
            'roles' => Role::orderBy('name')->get(['key', 'name']),
            'forced' => DemoDb::forcedRoles(),
        ]);
    }

    public function save(Request $r)
    {
        abort_if(DemoDb::active(), 403);
        $on = $r->boolean('demo_mode');
        if ($on && ! DemoDb::ready()) {
            return back()->with('error', __('Build the demo database first.'));
        }
        $roles = array_values(array_intersect((array) $r->input('roles', []), Role::pluck('key')->all()));
        DemoDb::setSetting('system.demo_mode', $on ? 1 : 0);
        DemoDb::setSetting('system.demo_roles', implode(',', $roles));
        Audit::log('system.demo_mode', null, null, ['on' => $on, 'roles' => $roles]);

        return back()->with('ok', $on ? __('Demo mode is ON.') : __('Demo mode is OFF: everybody works in the production database.'));
    }

    /** the demo database connection: SQLite file on this server, or a second MySQL database (tested before it is saved) */
    public function connection(Request $r)
    {
        abort_if(DemoDb::active(), 403);
        $driver = $r->input('driver') === 'mysql' ? 'mysql' : 'sqlite';
        $old = json_decode((string) DemoDb::setting('system.demo_conn'), true) ?: [];
        if ($driver === 'mysql') {
            $d = $r->validate(['host' => 'required|string|max:190', 'port' => 'nullable|integer', 'database' => 'required|string|max:64', 'username' => 'required|string|max:64', 'password' => 'nullable|string|max:190']);
            $c = ['driver' => 'mysql', 'host' => $d['host'], 'port' => (string) ($d['port'] ?? 3306), 'database' => $d['database'], 'username' => $d['username'],
                // a blank password keeps the saved one
                'password' => filled($d['password'] ?? null) ? \Illuminate\Support\Facades\Crypt::encryptString($d['password']) : ($old['password'] ?? '')];
        } else {
            $c = ['driver' => 'sqlite', 'file' => 'demo.sqlite'];
        }
        if ($err = DemoDb::testConnection(DemoDb::connectionConfig($c))) {
            return back()->withInput($r->except('password'))->with('error', __('Cannot use this demo database').': '.\Illuminate\Support\Str::limit($err, 300));
        }
        DemoDb::setSetting('system.demo_conn', json_encode($c));
        DemoDb::reset();
        Audit::log('system.demo_connection', null, null, ['driver' => $driver, 'host' => $c['host'] ?? null, 'database' => $c['database'] ?? null]);

        return back()->with('ok', __('Demo database connection saved. Press “Build the demo database” if it is empty.'));
    }

    public function build(Request $r)
    {
        abort_if(DemoDb::active(), 403);
        $res = DemoDb::build();
        DemoDb::setSetting('system.demo_built', now()->format('d M Y h:i A'));
        Audit::log('system.demo_build', null, null, $res);

        return back()->with('ok', __('Demo database ready: :users people, built in :s s.', ['users' => $res['users'], 's' => $res['seconds']]));
    }
}
