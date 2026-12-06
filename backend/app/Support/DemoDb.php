<?php

namespace App\Support;

use App\Models\User;
use App\Services\LedgerService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Demo mode: a second, separate database filled with demo data.
 *  - Production users always work in the production database.
 *  - When the Super Admin turns demo mode ON, demo accounts (people who exist only in the demo database, or anyone who
 *    ticks "Demo" on the login screen) work in the demo database, and the roles the Super Admin "forces" to demo are sent
 *    there too (as the demo person with the same ID, or with the same role).
 *  - The Super Admin can switch into any demo account to test it, even when demo mode is off.
 * The demo database is a SQLite file in storage/ (nothing to set up on the server) unless DEMO_DB_CONNECTION=mysql.
 * The switch, the forced roles and the web sessions always live in the production database.
 */
class DemoDb
{
    public const CONN = 'demo';

    public const TOKEN_PREFIX = 'demo~';

    protected static ?string $prod = null;

    protected static ?bool $ready = null;

    /** the production connection name (the default one at boot) */
    public static function prod(): string
    {
        return static::$prod ??= (config('database.default') === self::CONN ? env('DB_CONNECTION', 'mysql') : config('database.default'));
    }

    /** forget what this process knows (tests run many requests in one process) */
    public static function reset(): void
    {
        static::$ready = null;
        static::$prod = null;
        static::$configured = false;
    }

    public static function active(): bool
    {
        return DB::getDefaultConnection() === self::CONN;
    }

    /** Work in the demo (true) or the production (false) database for the rest of this request. */
    public static function use(bool $demo): void
    {
        if ($demo) {
            static::configure();
        }
        $target = $demo ? self::CONN : static::prod();
        if (DB::getDefaultConnection() === $target) {
            return;
        }
        DB::setDefaultConnection($target);
        Features::flush();
        LedgerService::flush();
        \App\Services\MemberService::flush();
    }

    /** a setting from the production database (demo mode is switched there) */
    public static function setting(string $key, $default = null)
    {
        try {
            $v = DB::connection(static::prod())->table('settings')->where('key', $key)->value('value');
        } catch (\Throwable) {
            $v = null;
        }

        return $v ?? (config('groupops.settings')[$key] ?? $default);
    }

    public static function setSetting(string $key, $value): void
    {
        DB::connection(static::prod())->table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now()]);
        Features::flush();
    }

    protected static bool $configured = false;

    /**
     * The demo connection the Super Admin chose (Super Admin → Demo & production → Demo database connection), stored in
     * the production database: SQLite (a file on the server, default) or a second MySQL database. Without it the
     * server settings (.env DEMO_DB_*) are used.
     */
    public static function configure(bool $force = false): void
    {
        if (static::$configured && ! $force) {
            return;
        }
        static::$configured = true;
        $raw = static::setting('system.demo_conn');
        $c = $raw ? json_decode((string) $raw, true) : null;
        if (! is_array($c) || empty($c['driver'])) {
            return;
        }
        $cfg = static::connectionConfig($c);
        if ($cfg) {
            config(['database.connections.'.self::CONN => $cfg]);
            DB::purge(self::CONN);
        }
    }

    /** a Laravel connection array from what the Super Admin typed */
    public static function connectionConfig(array $c): ?array
    {
        if (($c['driver'] ?? '') === 'mysql') {
            $pass = '';
            if (! empty($c['password'])) {
                try {
                    $pass = \Illuminate\Support\Facades\Crypt::decryptString($c['password']);
                } catch (\Throwable) {
                    $pass = '';
                }
            }

            return ['driver' => 'mysql', 'host' => $c['host'] ?? '127.0.0.1', 'port' => (string) ($c['port'] ?? '3306'), 'database' => $c['database'] ?? '',
                'username' => $c['username'] ?? '', 'password' => $pass, 'unix_socket' => '', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci',
                'prefix' => '', 'prefix_indexes' => true, 'strict' => true, 'engine' => null];
        }
        if (($c['driver'] ?? '') === 'sqlite') {
            return ['driver' => 'sqlite', 'database' => storage_path('app/demo/'.preg_replace('/[^A-Za-z0-9_.-]/', '', $c['file'] ?? 'demo.sqlite')), 'prefix' => '',
                'foreign_key_constraints' => true, 'busy_timeout' => 5000, 'journal_mode' => 'wal', 'synchronous' => 'normal'];
        }

        return null;
    }

    /** try a connection before saving it: null = works, otherwise the error */
    public static function testConnection(array $cfg): ?string
    {
        if ($cfg['driver'] === 'sqlite') {
            return extension_loaded('pdo_sqlite') ? null : 'The PHP SQLite extension is missing on this server.';
        }
        config(['database.connections.demo_try' => $cfg]);
        try {
            DB::purge('demo_try');
            DB::connection('demo_try')->getPdo();
            $prod = config('database.connections.'.static::prod());
            if (($prod['host'] ?? null) === $cfg['host'] && ($prod['database'] ?? null) === $cfg['database']) {
                return 'That is the production database. The demo database must be a different one.';
            }

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        } finally {
            DB::purge('demo_try');
        }
    }

    /** Can this server hold a demo database at all? */
    public static function supported(): bool
    {
        static::configure();
        $cfg = config('database.connections.'.self::CONN);
        if (! $cfg) {
            return false;
        }

        return $cfg['driver'] !== 'sqlite' || extension_loaded('pdo_sqlite');
    }

    /** The demo database exists and has people in it. */
    public static function ready(): bool
    {
        if (static::$ready !== null) {
            return static::$ready;
        }
        if (! static::supported()) {
            return static::$ready = false;
        }
        $cfg = config('database.connections.'.self::CONN);
        if ($cfg['driver'] === 'sqlite' && $cfg['database'] !== ':memory:' && ! is_file($cfg['database'])) {
            return static::$ready = false;
        }
        try {
            return static::$ready = DB::connection(self::CONN)->table('users')->exists();
        } catch (\Throwable) {
            return static::$ready = false;
        }
    }

    public static function modeOn(): bool
    {
        return (bool) (int) static::setting('system.demo_mode', 0) && static::ready();
    }

    /** role keys whose people are sent to the demo database while demo mode is on */
    public static function forcedRoles(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) static::setting('system.demo_roles', '')))));
    }

    /** (Re)build the demo database with fresh demo data. */
    public static function build(): array
    {
        if (! static::supported()) {
            throw new \App\Exceptions\BizException('This server cannot keep a demo database (the PHP SQLite extension is missing). Set DEMO_DB_CONNECTION=mysql and the DEMO_DB_* values.');
        }
        @set_time_limit(0);
        @ini_set('memory_limit', '1024M');
        $cfg = config('database.connections.'.self::CONN);
        if ($cfg['driver'] === 'sqlite' && $cfg['database'] !== ':memory:') {
            @mkdir(dirname($cfg['database']), 0775, true);
            if (! is_file($cfg['database'])) {
                touch($cfg['database']);
            }
        }
        $started = microtime(true);
        $was = DB::getDefaultConnection();
        $me = auth()->user(); // the demo seeders sign demo people in and out
        Features::flush();
        LedgerService::flush();
        try {
            Artisan::call('migrate:fresh', ['--database' => self::CONN, '--force' => true, '--seed' => true]);
            // demo-only extras: assets, members + referral bills, movement trails
            Artisan::call('db:seed', ['--database' => self::CONN, '--force' => true, '--class' => \Database\Seeders\DemoExtrasSeeder::class]);
            static::use(true);
            Features::setSetting('requisitions.warehouse_hub', 1); // same as the demo SQL file
        } finally {
            DB::setDefaultConnection($was);
            $me ? auth()->setUser($me) : auth()->forgetUser();
            Features::flush();
            LedgerService::flush();
            static::$ready = null;
        }

        return ['seconds' => round(microtime(true) - $started, 1), 'users' => DB::connection(self::CONN)->table('users')->count()];
    }

    /**
     * Who signs in, and where: [User, demo?] or null. Leaves the right database active.
     * $wantDemo = the person ticked "Demo" on the login screen.
     */
    public static function login(string $login, string $password, bool $wantDemo = false): ?array
    {
        static::use(false);
        $on = static::modeOn();
        $check = fn (?User $u) => $u && Hash::check($password, $u->password) ? $u : null;
        if ($wantDemo && $on) {
            static::use(true);
            if ($u = $check(User::findForLogin($login))) {
                return [$u, true];
            }
            static::use(false);

            return null;
        }
        if ($u = $check(User::findForLogin($login))) {
            if ($on && ! $u->is_super_admin && in_array($u->role?->key, static::forcedRoles(), true) && ($demo = static::counterpart($u))) {
                return [$demo, true];
            }

            return [$u, false];
        }
        if ($on) {
            static::use(true);
            if ($u = $check(User::findForLogin($login))) {
                return [$u, true];
            }
            static::use(false);
        }

        return null;
    }

    /** The demo person for a production user of a "forced" role: same ID, else someone with the same role. Leaves demo active. */
    public static function counterpart(User $prod): ?User
    {
        $code = $prod->employee_code;
        $role = $prod->role?->key;
        static::use(true);
        $u = User::where('employee_code', $code)->where('status', 'ACTIVE')->whereHas('role', fn ($q) => $q->where('key', $role))->first()
            ?? User::where('status', 'ACTIVE')->whereHas('role', fn ($q) => $q->where('key', $role))->when($prod->location?->code, fn ($q, $c) => $q->orderByRaw('location_id = (select id from locations where code = ?) desc', [$c]))->orderBy('id')->first();
        if (! $u) {
            static::use(false);
        }

        return $u;
    }

    /** API tokens of the demo database carry a prefix so the server knows which database to look them up in. */
    public static function token(string $plain): string
    {
        return static::active() ? self::TOKEN_PREFIX.$plain : $plain;
    }

    public static function status(): array
    {
        static::configure();
        $cfg = config('database.connections.'.self::CONN) ?? [];
        $info = ['supported' => static::supported(), 'ready' => static::ready(), 'mode' => (bool) (int) static::setting('system.demo_mode', 0),
            'driver' => $cfg['driver'] ?? '—', 'where' => ($cfg['driver'] ?? '') === 'sqlite' ? basename((string) ($cfg['database'] ?? '')) : ($cfg['database'] ?? ''),
            'users' => 0, 'orders' => 0, 'size_mb' => null, 'built' => static::setting('system.demo_built'),
            'host' => $cfg['host'] ?? null, 'username' => $cfg['username'] ?? null, 'prod' => ['driver' => config('database.connections.'.static::prod().'.driver'), 'host' => config('database.connections.'.static::prod().'.host'), 'database' => config('database.connections.'.static::prod().'.database')]];
        if ($info['ready']) {
            try {
                $info['users'] = DB::connection(self::CONN)->table('users')->count();
                $info['orders'] = DB::connection(self::CONN)->table('pos_orders')->count();
            } catch (\Throwable) {
            }
            if (($cfg['driver'] ?? '') === 'sqlite' && is_file((string) $cfg['database'])) {
                $info['size_mb'] = round(filesize($cfg['database']) / 1048576, 1);
            }
        }

        return $info;
    }
}
