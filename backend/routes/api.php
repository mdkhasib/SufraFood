<?php

use App\Http\Controllers\Api\AttendanceController as A;
use App\Http\Controllers\Api\AuthController as Auth;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\OpsController as Ops;
use App\Http\Controllers\Api\PeopleController as People;
use App\Http\Controllers\Api\PortalController;
use App\Http\Controllers\Api\PurchaseController as Pur;
use App\Http\Controllers\Api\RequisitionController as Req;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\StaffController as Staff;
use App\Models\AppError;
use App\Models\AppNotification;
use App\Models\Task;
use App\Services\TrackingService;
use App\Support\Brand;
use App\Support\DemoDb;
use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [Auth::class, 'login'])->middleware('throttle:20,1');
// the app reports errors it meets (camera, face scan …) — also before sign-in
Route::post('/app-errors', function (Request $r) {
    $u = auth('sanctum')->user();
    AppError::create(['user_id' => $u?->id, 'where' => mb_substr((string) $r->input('where', 'app'), 0, 60), 'message' => mb_substr((string) $r->input('message', ''), 0, 8000),
        'device' => mb_substr((string) $r->input('device', ''), 0, 190) ?: null, 'app_version' => mb_substr((string) $r->input('version', ''), 0, 20) ?: null]);

    return ['ok' => true];
})->middleware('throttle:30,1');
Route::get('/ping', fn () => ['ok' => true, 'app' => config('app.name'), 'time' => now()->toIso8601String()]);
Route::get('/branding', fn () => ['name' => Brand::name(), 'name_bn' => Features::setting('company.name_bn'), 'tagline' => Features::setting('company.tagline'), 'logo' => Brand::logoUrl(), 'initials' => Brand::initials(), 'demo_mode' => DemoDb::modeOn()]);

// the newest Android app on this server: the app's profile shows "Update" when its own build is older
Route::get('/app-version', function () {
    $rel = (array) config('groupops.app_release');
    $file = public_path('downloads/sufra-groupops.apk');
    $size = is_file($file) ? filesize($file) : 0;
    $ready = $size > 0 && (empty($rel['bytes']) || (int) $rel['bytes'] === $size);

    return ['version' => $rel['version'] ?? null, 'build' => (int) ($rel['build'] ?? 0), 'notes' => $rel['notes'] ?? null,
        'ready' => $ready, 'size' => $size, 'url' => route('apk')];
});

// ---------- backup server: the main server sends its sales here (Company settings → Backup server) ----------
Route::middleware(['throttle:120,1', 'backup.key'])->prefix('backup')->controller(BackupController::class)->group(function () {
    Route::get('/ping', 'ping');
    Route::post('/sales', 'store');
});

// ---------- websites: public information (site key only) ----------
Route::middleware('site')->prefix('site')->group(function () {
    Route::get('/company', [SiteController::class, 'company']);
    Route::get('/brands', [SiteController::class, 'brands']);
    Route::get('/branches', [SiteController::class, 'branches']);
    Route::get('/people', [SiteController::class, 'people']);
    Route::get('/people/{slug}', [SiteController::class, 'digitalCard']);
    Route::get('/cards/verify/{code}', [SiteController::class, 'verify']);
});
// a picture tag cannot send a key: these links carry a signature instead
Route::get('/site/portrait/{profile}', [SiteController::class, 'portrait'])->name('site.portrait')->middleware('signed');

// ---------- website portal: sign in (site key), then the person's own token ----------
Route::post('/portal/login', [PortalController::class, 'login'])->middleware('site:portal');
Route::middleware(['site:portal', 'auth:sanctum', 'portal.token'])->prefix('portal')->controller(PortalController::class)->group(function () {
    Route::post('/password', 'password')->middleware('throttle:10,15');
    Route::get('/me', 'me');
    Route::get('/cards', 'cards');
    Route::get('/cards/{id}/file', 'cardFile')->whereNumber('id')->middleware('throttle:60,1');
    Route::post('/cards/{id}/reprint', 'reprint')->whereNumber('id');
    Route::get('/change-requests', 'changeRequests');
    Route::post('/change-requests', 'createChangeRequest')->middleware('throttle:20,60');
    // the full name: PHP has a built-in class called Directory
    Route::get('/directory', [PortalController::class, 'directory']);
    Route::post('/letters', 'letter')->middleware('throttle:30,60');
    Route::post('/erp-link', 'erpLink')->middleware('throttle:10,1');
});

Route::middleware(['auth:sanctum', 'portal.token'])->group(function () {
    Route::post('/logout', [Auth::class, 'logout']);
    Route::get('/me', [Auth::class, 'me']);
    Route::get('/switch-accounts', [Auth::class, 'switchAccounts']);
    Route::post('/switch-accounts/{user}', [Auth::class, 'switchTo'])->middleware('throttle:30,1');
    Route::post('/me/language', [Auth::class, 'language']);
    Route::get('/home', [Auth::class, 'home']);
    // the app asks this every 30 s and rings for what is new
    Route::get('/alerts', function (Request $r) {
        $u = $r->user();

        return [
            'tasks' => Task::where('assignee_id', $u->id)->where('status', 'ASSIGNED')->latest('id')->limit(20)->get()
                ->map(fn ($t) => ['id' => $t->id, 'title' => app()->getLocale() === 'bn' && $t->title_bn ? $t->title_bn : $t->title]),
            'notifications' => AppNotification::where('user_id', $u->id)->whereNull('read_at')->latest('id')->limit(20)->get(['id', 'title', 'body']),
        ];
    });
    Route::get('/notifications', [Auth::class, 'notifications']);
    Route::post('/notifications/read-all', [Auth::class, 'readAll']);
    Route::get('/dashboard', [Auth::class, 'dashboard'])->middleware('perm:reports.management');

    // attendance & shifts
    Route::post('/attendance/check-in', [A::class, 'checkIn'])->middleware('perm:attendance.self');
    Route::post('/attendance/check-out', [A::class, 'checkOut'])->middleware('perm:attendance.self');
    Route::get('/attendance/month', [A::class, 'month']);
    Route::get('/attendance/team', [A::class, 'team'])->middleware('perm:attendance.team_view');
    Route::get('/attendance/proxy-list', [A::class, 'proxyList']);
    Route::post('/attendance/proxy-check-in', [A::class, 'proxyCheckIn']);
    Route::post('/attendance/proxy-check-out', [A::class, 'proxyCheckOut']);
    Route::get('/attendance/proxy-grants', [A::class, 'grants'])->middleware('perm:attendance.proxy_grant');
    Route::post('/attendance/proxy-grants', [A::class, 'createGrant'])->middleware('perm:attendance.proxy_grant');
    Route::delete('/attendance/proxy-grants/{grant}', [A::class, 'revokeGrant'])->middleware('perm:attendance.proxy_grant');
    Route::post('/attendance/corrections', [A::class, 'correction'])->middleware('perm:attendance.correction_request');
    Route::post('/attendance/{attendance}/remote-decision', [A::class, 'remoteDecision'])->middleware('perm:attendance.team_view');
    Route::post('/attendance/{attendance}/ot-decision', [A::class, 'otDecision'])->middleware('perm:attendance.team_view');
    Route::get('/roster', [A::class, 'roster'])->middleware('perm:shifts.view_own');

    // tasks, team, leave, kpi, payroll
    Route::get('/tasks', [People::class, 'tasks'])->middleware('perm:tasks.view_own');
    Route::post('/tasks', [People::class, 'createTask'])->middleware('perm:tasks.assign');
    Route::post('/tasks/{task}/start', [People::class, 'startTask'])->middleware('perm:tasks.view_own');
    Route::post('/tasks/{task}/complete', [People::class, 'completeTask'])->middleware('perm:tasks.view_own');
    Route::post('/tasks/{task}/review', [People::class, 'reviewTask'])->middleware('perm:tasks.assign');
    Route::post('/tasks/{task}/remind', [People::class, 'remindTask'])->middleware('perm:tasks.assign|tasks.view_team');
    Route::get('/team', [People::class, 'team']);
    Route::get('/assign-options', [People::class, 'assignOptions'])->middleware('perm:tasks.assign');
    Route::get('/org', [People::class, 'org'])->middleware('perm:teams.view');
    Route::get('/teams', [People::class, 'teams'])->middleware('perm:teams.view');
    Route::get('/leave', [People::class, 'leave'])->middleware('perm:leave.request');
    Route::post('/leave', [People::class, 'requestLeave'])->middleware('perm:leave.request');
    Route::get('/kpi', [People::class, 'kpi'])->middleware('perm:kpi.view_own');
    Route::get('/kpi/team', [People::class, 'teamKpi'])->middleware('perm:kpi.view_team');
    Route::get('/payslips', [People::class, 'payslips'])->middleware('perm:payroll.view_own');
    Route::get('/salary-advances', [People::class, 'advances'])->middleware('perm:payroll.advance_request');
    Route::post('/salary-advances', [People::class, 'requestAdvance'])->middleware('perm:payroll.advance_request');

    // requisitions & approvals
    Route::get('/requisitions', [Req::class, 'index']);
    Route::get('/requisition-types', [Req::class, 'types']);
    Route::get('/items', [Req::class, 'items']);
    Route::post('/requisitions', [Req::class, 'store']);
    Route::get('/requisitions/{requisition}', [Req::class, 'show']);
    Route::post('/requisitions/{requisition}/{action}', [Req::class, 'action'])->where('action', '[a-z\-]+');
    Route::get('/drivers', [Req::class, 'drivers']);
    Route::get('/stock', [Req::class, 'stock'])->middleware('perm:inventory.view');
    Route::get('/approvals', [Req::class, 'approvals']);
    Route::post('/approvals/{step}', [Req::class, 'act']);

    // purchase
    Route::get('/purchases', [Pur::class, 'mine'])->middleware('perm:purchase.buy');
    Route::get('/purchases/{assignment}', [Pur::class, 'show']);
    Route::post('/purchases/{assignment}/accept', [Pur::class, 'accept'])->middleware('perm:purchase.buy');
    Route::post('/purchases/{assignment}/receipt', [Pur::class, 'receipt'])->middleware('perm:purchase.buy');
    Route::post('/purchases/{assignment}/delivered', [Pur::class, 'delivered'])->middleware('perm:purchase.buy');
    Route::get('/wallet', [Pur::class, 'wallet'])->middleware('perm:purchase.buy');
    Route::post('/claims', [Pur::class, 'claim'])->middleware('perm:purchase.buy');
    Route::get('/purchase/requests', [Pur::class, 'requests'])->middleware('perm:purchase.manage');
    Route::get('/purchase/options', [Pur::class, 'options'])->middleware('perm:purchase.manage');
    Route::post('/purchase/requests/{requisition}/assign', [Pur::class, 'assign'])->middleware('perm:purchase.manage');

    // waiter app, my wallet, shift swaps, face attendance
    Route::get('/waiter/tables', [Staff::class, 'waiterBoard']);
    Route::get('/waiter/menu', [Staff::class, 'menu']);
    Route::post('/waiter/orders', [Staff::class, 'waiterOrder'])->middleware('throttle:30,1');
    Route::get('/waiter/referral', [Staff::class, 'referral']);
    Route::get('/member', [Staff::class, 'member']);
    // on-duty position (branch geofence): the app sends it every few minutes while checked in
    Route::post('/track', fn (Request $r) => TrackingService::ping($r->user(), (float) $r->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180'])['lat'], (float) $r->input('lng'), $r->filled('accuracy') ? (float) $r->input('accuracy') : null))->middleware('throttle:30,1');
    Route::get('/my-wallet', [Staff::class, 'wallet']);
    Route::post('/my-wallet/withdraw', [Staff::class, 'withdraw']);
    Route::post('/me/payout', [Staff::class, 'payout']);
    Route::get('/shift-swaps', [Staff::class, 'swaps']);
    Route::post('/shift-swaps', [Staff::class, 'swapRequest'])->middleware('perm:shifts.swap');
    Route::post('/shift-swaps/{swap}/{action}', [Staff::class, 'swapAct'])->where('action', 'accept|decline|approve|reject|cancel');
    Route::get('/face/staff', [Staff::class, 'faceStaff']);
    Route::post('/face/enrol', [Staff::class, 'faceEnrol']);
    Route::post('/face/punch', [Staff::class, 'facePunch'])->middleware('throttle:40,1');
    Route::get('/face/pending', [Staff::class, 'facePending']);
    Route::post('/face/{user}/verify', [Staff::class, 'faceVerify']);

    // deliveries & production
    Route::get('/deliveries', [Ops::class, 'deliveries'])->middleware('perm:dispatch.drive');
    Route::post('/deliveries/{dispatch}/pickup', [Ops::class, 'pickup'])->middleware('perm:dispatch.drive');
    Route::post('/deliveries/{dispatch}/deliver', [Ops::class, 'deliver'])->middleware('perm:dispatch.drive');
    Route::get('/production', [Ops::class, 'production'])->middleware('perm:production.work|production.manage');
    Route::post('/production/{order}/{action}', [Ops::class, 'productionAction'])->middleware('perm:production.work|production.manage');
});
