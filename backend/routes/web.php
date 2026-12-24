<?php

use App\Http\Controllers\QrMenuController;
use App\Http\Controllers\Web\AccountingController;
use App\Http\Controllers\Web\AdminController;
use App\Http\Controllers\Web\AssetController;
use App\Http\Controllers\Web\AttendanceController;
use App\Http\Controllers\Web\AuthController;
use App\Http\Controllers\Web\BackupController;
use App\Http\Controllers\Web\CateringController;
use App\Http\Controllers\Web\CrudController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\DeliveryController;
use App\Http\Controllers\Web\DemoDbController;
use App\Http\Controllers\Web\ExpiryController;
use App\Http\Controllers\Web\FaceController;
use App\Http\Controllers\Web\HrController;
use App\Http\Controllers\Web\InventoryController;
use App\Http\Controllers\Web\MemberController;
use App\Http\Controllers\Web\ModulePlanController;
use App\Http\Controllers\Web\PosController;
use App\Http\Controllers\Web\PurchaseController;
use App\Http\Controllers\Web\ReportsController;
use App\Http\Controllers\Web\RequisitionController;
use App\Http\Controllers\Web\SalesReportController;
use App\Http\Controllers\Web\SetupController;
use App\Http\Controllers\Web\ShiftSwapController;
use App\Http\Controllers\Web\SwitchController;
use App\Http\Controllers\Web\TableCallController;
use App\Http\Controllers\Web\TaskController;
use App\Http\Controllers\Web\TeamController;
use App\Http\Controllers\Web\TrackingController;
use App\Http\Controllers\Web\WalletController;
use App\Http\Controllers\Web\WebsiteController;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AuthController::class, 'form'])->name('login');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:20,1');
Route::get('/lang/{lang}', [AuthController::class, 'lang'])->name('lang');
// sent as an Android package: PHP alone guesses "application/zip" from the bytes and phones then save it as .zip
Route::get('/download/app', fn () => file_exists(public_path('downloads/sufra-groupops.apk'))
    ? response()->download(public_path('downloads/sufra-groupops.apk'), 'sufra-groupops.apk', [
        'Content-Type' => 'application/vnd.android.package-archive',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-cache',
    ])
    : abort(404, 'APK not built yet'))->name('apk');
Route::get('/app', fn () => view('app-guide', ['download' => request()->boolean('download')]))->name('app.guide');

// QR table ordering: customers scan the code on their table (no login)
Route::get('/t/{token}', [QrMenuController::class, 'table'])->name('qr.table')->where('token', '[a-z0-9]{6,32}');
Route::get('/t/{token}/status', [QrMenuController::class, 'status'])->name('qr.status')->middleware('throttle:60,1');
Route::post('/t/{token}/order', [QrMenuController::class, 'order'])->name('qr.order')->middleware('throttle:10,1');
Route::post('/t/{token}/call', [QrMenuController::class, 'call'])->name('qr.call')->middleware('throttle:12,1');
Route::post('/t/{token}/pay', [QrMenuController::class, 'pay'])->name('qr.pay')->middleware('throttle:10,1');
Route::get('/b/{token}', [QrMenuController::class, 'branch'])->name('qr.branch')->where('token', '[a-z0-9]{6,32}');

// one-time link from the website portal
Route::get('/portal-link/{token}', [WebsiteController::class, 'portalLink'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:20,1');

Route::middleware('auth')->group(function () {
    // ID and visiting cards, website profiles, change requests, the letter pad
    Route::controller(WebsiteController::class)->group(function () {
        Route::middleware('perm:cards.manage')->group(function () {
            Route::get('/cards', 'cards')->name('cards.index');
            Route::post('/cards/bulk', 'bulk')->name('cards.bulk');
            Route::get('/cards/requests', 'requests')->name('cards.requests');
            Route::get('/cards/requests/{req}/photo', 'requestPhoto')->name('cards.requests.photo');
            Route::post('/cards/requests/{req}', 'decide')->name('cards.requests.decide');
            Route::get('/cards/{card}/preview/{side}', 'preview')->where('side', 'front|back')->name('cards.preview');
            Route::get('/cards/{card}/pdf', 'download')->name('cards.pdf');
            Route::post('/cards/{card}/cancel', 'cancel')->name('cards.cancel');
            Route::post('/people/{user}/cards', 'issue')->name('people.cards.issue');
        });
        Route::get('/people/{user}/web', 'person')->name('people.web');
        Route::post('/people/{user}/web', 'savePerson')->name('people.web.save');
        Route::get('/pad', 'pad')->name('pad')->middleware('perm:letters.create');
    });
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::post('/switch-back', [SwitchController::class, 'back'])->name('switch.back');
    Route::get('/', [DashboardController::class, 'index'])->name('home');
    Route::get('/notifications', [DashboardController::class, 'notifications'])->name('notifications');
    Route::post('/notifications/read', [DashboardController::class, 'readAll'])->name('notifications.read');
    Route::get('/approvals', [DashboardController::class, 'approvals'])->name('approvals');
    Route::post('/approvals/{step}', [DashboardController::class, 'act'])->name('approvals.act');
    Route::get('/profile', [DashboardController::class, 'profile'])->name('profile');
    Route::post('/profile/password', [DashboardController::class, 'password'])->name('profile.password');
    Route::post('/profile/payout', [WalletController::class, 'payout'])->name('profile.payout');

    // staff wallets (profit share) and withdrawals
    Route::get('/attendance/faces', [FaceController::class, 'index'])->name('faces.index')->middleware('perm:attendance.team_view');
    Route::post('/attendance/faces/{user}', [FaceController::class, 'verify'])->name('faces.verify')->middleware('perm:attendance.team_view');
    Route::get('/shift-swaps', [ShiftSwapController::class, 'index'])->name('swaps.index')->middleware('perm:shifts.swap|shifts.manage');
    Route::post('/shift-swaps', [ShiftSwapController::class, 'store'])->name('swaps.store')->middleware('perm:shifts.swap');
    Route::post('/shift-swaps/{swap}/{action}', [ShiftSwapController::class, 'act'])->name('swaps.act')->where('action', 'accept|decline|approve|reject|cancel');
    Route::get('/wallet', [WalletController::class, 'me'])->name('wallet');
    Route::post('/wallet/withdraw', [WalletController::class, 'request'])->name('wallet.request');
    Route::post('/wallet/withdraw/{withdrawal}/cancel', [WalletController::class, 'cancel'])->name('wallet.cancel');
    Route::get('/wallet/withdrawals', [WalletController::class, 'withdrawals'])->name('wallet.withdrawals')->middleware('perm:acc.manage');
    Route::post('/wallet/withdrawals/{withdrawal}', [WalletController::class, 'decide'])->name('wallet.decide')->middleware('perm:acc.manage');
    Route::get('/profit-share', [WalletController::class, 'rules'])->name('share.rules');
    Route::post('/profit-share', [WalletController::class, 'saveRule'])->name('share.rules.save');
    Route::post('/profit-share/{rule}/toggle', [WalletController::class, 'toggleRule'])->name('share.rules.toggle');

    // Super Admin
    Route::middleware('super')->prefix('super')->name('super.')->group(function () {
        Route::get('/website-keys', [WebsiteController::class, 'keys'])->name('keys');
        Route::post('/website-keys', [WebsiteController::class, 'saveKey'])->name('keys.save');
        Route::post('/website-keys/{client}', [WebsiteController::class, 'updateKey'])->name('keys.update');
        Route::get('/start-up-plan', [ModulePlanController::class, 'index'])->name('plan');
        Route::post('/start-up-plan/opening', [ModulePlanController::class, 'opening'])->name('plan.opening');
        Route::post('/start-up-plan/{stage}/start', [ModulePlanController::class, 'start'])->name('plan.start');
        Route::post('/start-up-plan/{stage}/pause', [ModulePlanController::class, 'stop'])->name('plan.stop');
        Route::get('/features', [AdminController::class, 'features'])->name('features');
        Route::post('/features/{feature}', [AdminController::class, 'updateFeature'])->name('features.update');
        Route::post('/features-bulk', [AdminController::class, 'bulk'])->name('features.bulk');
        Route::post('/modules/{module}', [AdminController::class, 'updateModule'])->name('modules.update');
        Route::get('/admins', [AdminController::class, 'admins'])->name('admins');
        Route::post('/admins/{user}', [AdminController::class, 'toggleAdmin'])->name('admins.toggle');
        Route::get('/audit', [AdminController::class, 'audit'])->name('audit');
        Route::get('/demo-accounts', [AdminController::class, 'demo'])->name('demo');
        Route::post('/switch/{user}', [SwitchController::class, 'to'])->name('switch');
        Route::post('/switch-demo/{user}', [SwitchController::class, 'toDemo'])->name('switch.demo')->whereNumber('user');
        Route::get('/demo-db', [DemoDbController::class, 'index'])->name('demodb');
        Route::post('/demo-db', [DemoDbController::class, 'save'])->name('demodb.save');
        Route::post('/demo-db/build', [DemoDbController::class, 'build'])->name('demodb.build');
        Route::post('/demo-db/connection', [DemoDbController::class, 'connection'])->name('demodb.connection');
        Route::get('/app-errors', [AdminController::class, 'appErrors'])->name('app_errors');
    });

    // Company settings: Super Admin, or Company Admins when the Super Admin allows it (checked in the controller)
    Route::get('/setup/settings', [SetupController::class, 'settings'])->name('setup.settings');
    Route::post('/setup/settings', [SetupController::class, 'saveSettings'])->name('setup.settings.save');
    Route::get('/setup/settings/bill-preview', [SetupController::class, 'billPreview'])->name('setup.bill.preview');

    // Company Admin setup
    Route::middleware('admin')->prefix('setup')->name('setup.')->group(function () {
        Route::get('/staff-meals', [SetupController::class, 'staffMeals'])->name('staff_meals');
        Route::post('/staff-meals', [SetupController::class, 'saveStaffMeals'])->name('staff_meals.save');
        Route::get('/roles', [SetupController::class, 'roles'])->name('roles');
        Route::post('/roles', [SetupController::class, 'saveRoles'])->name('roles.save');
        Route::post('/roles/new', [SetupController::class, 'newRole'])->name('roles.new');
        Route::post('/roles/{role}/edit', [SetupController::class, 'updateRole'])->name('roles.update');
        Route::delete('/roles/{role}', [SetupController::class, 'deleteRole'])->name('roles.delete');
        Route::get('/approval-rules', [SetupController::class, 'rules'])->name('rules');
        Route::post('/approval-rules', [SetupController::class, 'saveRule'])->name('rules.save');
        Route::delete('/approval-rules/{rule}', [SetupController::class, 'deleteRule'])->name('rules.delete');
        Route::post('/request-categories', [SetupController::class, 'saveCategory'])->name('categories.save');
        Route::post('/request-categories/{category}/toggle', [SetupController::class, 'toggleCategory'])->name('categories.toggle');
        Route::get('/delegations', [SetupController::class, 'delegations'])->name('delegations');
        Route::post('/delegations', [SetupController::class, 'saveDelegation'])->name('delegations.save');
        Route::delete('/delegations/{delegation}', [SetupController::class, 'deleteDelegation'])->name('delegations.delete');
        Route::post('/locations/{location}/geofence', [SetupController::class, 'geofence'])->name('geofence');
    });

    // generic master-data screens (permission checked per resource)
    Route::get('/m/{res}', [CrudController::class, 'index'])->name('crud.index');
    Route::get('/m/{res}/create', [CrudController::class, 'create'])->name('crud.create');
    Route::post('/m/{res}', [CrudController::class, 'store'])->name('crud.store');
    Route::get('/m/{res}/{id}/edit', [CrudController::class, 'edit'])->name('crud.edit');
    Route::put('/m/{res}/{id}', [CrudController::class, 'update'])->name('crud.update');
    Route::delete('/m/{res}/{id}', [CrudController::class, 'destroy'])->name('crud.destroy');
    Route::post('/m/users/{id}/reset-device', [CrudController::class, 'resetDevice'])->name('crud.reset-device');

    // Tasks
    Route::get('/tasks', [TaskController::class, 'index'])->name('tasks')->middleware('perm:tasks.view_own|tasks.view_team');
    Route::post('/tasks', [TaskController::class, 'store'])->name('tasks.store')->middleware('perm:tasks.assign');
    Route::post('/tasks/{task}/{action}', [TaskController::class, 'action'])->name('tasks.action')->middleware('perm:tasks.view_own|tasks.assign');
    Route::get('/task-templates', [TaskController::class, 'templates'])->name('tasks.templates')->middleware('perm:tasks.templates');
    Route::post('/task-templates', [TaskController::class, 'saveTemplate'])->name('tasks.templates.save')->middleware('perm:tasks.templates');
    Route::post('/task-templates/{template}/toggle', [TaskController::class, 'toggleTemplate'])->name('tasks.templates.toggle')->middleware('perm:tasks.templates');

    // Teams & org chart
    Route::get('/org', [TeamController::class, 'org'])->name('org')->middleware('perm:teams.view');
    Route::post('/org/{user}/manager', [TeamController::class, 'setManager'])->name('org.manager')->middleware('perm:teams.manage');
    Route::get('/teams', [TeamController::class, 'teams'])->name('teams')->middleware('perm:teams.view');
    Route::post('/teams', [TeamController::class, 'saveTeam'])->name('teams.save')->middleware('perm:teams.manage');
    Route::delete('/teams/{team}', [TeamController::class, 'deleteTeam'])->name('teams.delete')->middleware('perm:teams.manage');

    // Attendance & HR
    Route::get('/attendance/team', [AttendanceController::class, 'team'])->name('attendance.team')->middleware('perm:attendance.team_view');
    Route::post('/attendance/{attendance}/decide/{what}', [AttendanceController::class, 'decide'])->name('attendance.decide')->middleware('perm:attendance.team_view');
    Route::get('/attendance/report', [AttendanceController::class, 'report'])->name('attendance.report')->middleware('perm:attendance.team_view|attendance.manage');
    Route::get('/attendance/me', [AttendanceController::class, 'me'])->name('attendance.me');
    Route::get('/roster', [AttendanceController::class, 'roster'])->name('roster')->middleware('perm:shifts.manage');
    Route::post('/roster', [AttendanceController::class, 'saveRoster'])->name('roster.save')->middleware('perm:shifts.manage');
    Route::post('/roster/copy', [AttendanceController::class, 'copyWeek'])->name('roster.copy')->middleware('perm:shifts.manage');
    Route::get('/proxy-grants', [AttendanceController::class, 'grants'])->name('proxy')->middleware('perm:attendance.proxy_grant');
    Route::post('/proxy-grants', [AttendanceController::class, 'saveGrant'])->name('proxy.save')->middleware('perm:attendance.proxy_grant');
    Route::post('/proxy-grants/{grant}/revoke', [AttendanceController::class, 'revoke'])->name('proxy.revoke')->middleware('perm:attendance.proxy_grant');
    Route::get('/leave', [HrController::class, 'leave'])->name('leave')->middleware('perm:leave.request|leave.manage');
    Route::post('/leave', [HrController::class, 'requestLeave'])->name('leave.request')->middleware('perm:leave.request');
    Route::get('/payroll', [HrController::class, 'payroll'])->name('payroll')->middleware('perm:payroll.manage|acc.manage');
    Route::post('/payroll/generate', [HrController::class, 'generate'])->name('payroll.generate')->middleware('perm:payroll.manage');
    Route::get('/payroll/{run}', [HrController::class, 'run'])->name('payroll.run')->middleware('perm:payroll.manage|acc.manage');
    Route::post('/payroll/{run}/{action}', [HrController::class, 'runAction'])->name('payroll.action')->middleware('perm:payroll.manage|acc.manage');
    Route::get('/payslips', [HrController::class, 'payslips'])->name('payslips')->middleware('perm:payroll.view_own');
    Route::get('/payslip/{payslip}', [HrController::class, 'payslip'])->name('payslip');
    Route::get('/salary-advances', [HrController::class, 'advances'])->name('advances');
    Route::post('/salary-advances', [HrController::class, 'requestAdvance'])->name('advances.request')->middleware('perm:payroll.advance_request');
    Route::post('/salary-advances/{advance}/pay', [HrController::class, 'payAdvance'])->name('advances.pay')->middleware('perm:acc.manage');
    Route::get('/kpi', [HrController::class, 'kpi'])->name('kpi')->middleware('perm:kpi.view_own|kpi.view_team');

    // Requisitions
    Route::get('/requisitions', [RequisitionController::class, 'index'])->name('req.index');
    Route::get('/requisitions/new', [RequisitionController::class, 'create'])->name('req.create');
    Route::post('/requisitions', [RequisitionController::class, 'store'])->name('req.store');
    Route::get('/requisitions/{requisition}', [RequisitionController::class, 'show'])->name('req.show');
    Route::post('/requisitions/{requisition}/{action}', [RequisitionController::class, 'action'])->name('req.action');
    Route::get('/standing-orders', [RequisitionController::class, 'standing'])->name('req.standing')->middleware('perm:req.standing');
    Route::post('/standing-orders', [RequisitionController::class, 'saveStanding'])->name('req.standing.save')->middleware('perm:req.standing');

    // Inventory & production
    Route::get('/stock', [InventoryController::class, 'stock'])->name('inv.stock')->middleware('perm:inventory.view');
    Route::get('/stock/movements', [InventoryController::class, 'movements'])->name('inv.movements')->middleware('perm:inventory.view');
    Route::get('/stock/ready-food-report', [InventoryController::class, 'readyStock'])->name('inv.ready')->middleware('perm:inventory.view|reports.management');
    Route::get('/expiry', [ExpiryController::class, 'index'])->name('expiry.index')->middleware('perm:inventory.view|production.work|production.manage');
    Route::post('/expiry', [ExpiryController::class, 'store'])->name('expiry.store')->middleware('perm:inventory.view|production.work|production.manage');
    Route::get('/expiry/{batch}/labels', [ExpiryController::class, 'labels'])->name('expiry.labels')->middleware('perm:inventory.view|production.work|production.manage');
    Route::post('/expiry/{batch}/{how}', [ExpiryController::class, 'close'])->name('expiry.close')->where('how', 'finish|discard')->middleware('perm:inventory.view|production.work|production.manage');
    Route::post('/stock/count', [InventoryController::class, 'count'])->name('inv.count')->middleware('perm:inventory.count');
    Route::post('/stock/wastage', [InventoryController::class, 'wastage'])->name('inv.wastage')->middleware('perm:inventory.wastage');
    Route::get('/recipes', [InventoryController::class, 'recipes'])->name('inv.recipes')->middleware('perm:inventory.view|production.manage');
    Route::post('/recipes/{item}', [InventoryController::class, 'saveRecipe'])->name('inv.recipes.save')->middleware('perm:production.manage|inventory.manage');
    Route::get('/production', [InventoryController::class, 'production'])->name('prod.index')->middleware('perm:production.manage|production.work');
    Route::post('/production/{action}', [InventoryController::class, 'productionAction'])->name('prod.action')->middleware('perm:production.manage|production.work');
    Route::get('/deliveries', [InventoryController::class, 'deliveries'])->name('deliveries')->middleware('perm:dispatch.drive|req.fulfil');

    // Purchase
    Route::get('/purchase', [PurchaseController::class, 'index'])->name('pur.index')->middleware('perm:purchase.manage|purchase.buy');
    Route::post('/purchase/{requisition}/assign', [PurchaseController::class, 'assign'])->name('pur.assign')->middleware('perm:purchase.manage');
    Route::get('/purchase/assignment/{assignment}', [PurchaseController::class, 'assignment'])->name('pur.assignment');
    Route::post('/purchase/assignment/{assignment}/{action}', [PurchaseController::class, 'assignmentAction'])->name('pur.assignment.action')->middleware('perm:purchase.buy');
    Route::get('/wallets', [PurchaseController::class, 'wallets'])->name('pur.wallets')->middleware('perm:purchase.advance|purchase.manage|purchase.buy');
    Route::post('/wallets/{user}/{action}', [PurchaseController::class, 'walletAction'])->name('pur.wallet.action')->middleware('perm:purchase.advance');
    Route::get('/claims', [PurchaseController::class, 'claims'])->name('pur.claims');
    Route::post('/claims', [PurchaseController::class, 'newClaim'])->name('pur.claims.new')->middleware('perm:purchase.buy');
    Route::post('/claims/{claim}/pay', [PurchaseController::class, 'payClaim'])->name('pur.claims.pay')->middleware('perm:acc.manage');
    Route::get('/vendor-bills', [PurchaseController::class, 'bills'])->name('pur.bills')->middleware('perm:acc.view|purchase.manage');
    Route::post('/vendor-bills/{bill}/pay', [PurchaseController::class, 'payBill'])->name('pur.bills.pay')->middleware('perm:acc.manage');

    // Catering
    Route::get('/catering', [CateringController::class, 'index'])->name('cat.index')->middleware('perm:catering.manage');
    Route::get('/catering/new', [CateringController::class, 'create'])->name('cat.create')->middleware('perm:catering.manage');
    Route::post('/catering', [CateringController::class, 'store'])->name('cat.store')->middleware('perm:catering.manage');
    Route::get('/catering/{event}', [CateringController::class, 'show'])->name('cat.show')->middleware('perm:catering.manage');
    Route::post('/catering/{event}/{action}', [CateringController::class, 'action'])->name('cat.action')->middleware('perm:catering.manage');

    // POS (web only)
    Route::get('/pos', [PosController::class, 'index'])->name('pos')->middleware('perm:pos.sell');
    Route::post('/pos/shift/open', [PosController::class, 'open'])->name('pos.open')->middleware('perm:pos.sell');
    Route::post('/pos/shift/close', [PosController::class, 'close'])->name('pos.close')->middleware('perm:pos.sell');
    Route::get('/pos/ping', [PosController::class, 'ping'])->name('pos.ping')->middleware('perm:pos.sell');
    Route::post('/pos/sync', [PosController::class, 'sync'])->name('pos.sync')->middleware('perm:pos.sell');
    Route::post('/pos/orders', [PosController::class, 'store'])->name('pos.store')->middleware('perm:pos.sell');
    Route::post('/pos/staff-meal', [PosController::class, 'staffMeal'])->name('pos.staff_meal')->middleware('perm:pos.sell');
    Route::post('/pos/orders/{order}/pay', [PosController::class, 'pay'])->name('pos.pay')->middleware('perm:pos.sell');
    Route::post('/pos/orders/{order}/update', [PosController::class, 'update'])->name('pos.update')->middleware('perm:pos.sell');
    Route::post('/pos/orders/{order}/kot', [PosController::class, 'sendKot'])->name('pos.kot')->middleware('perm:pos.sell');
    Route::get('/pos/orders/{order}/kot-ticket', [PosController::class, 'kotTicket'])->name('pos.kot.ticket')->middleware('perm:pos.sell|pos.kds');
    Route::post('/pos/orders/{order}/void', [PosController::class, 'void'])->name('pos.void')->middleware('perm:pos.void');
    Route::get('/pos/orders', [PosController::class, 'orders'])->name('pos.orders')->middleware('perm:pos.sell|pos.void');
    Route::get('/pos/recent', [BackupController::class, 'recent'])->name('pos.recent')->middleware('perm:pos.sell|pos.void');
    Route::post('/pos/backup', [BackupController::class, 'send'])->name('pos.backup')->middleware('perm:pos.sell|pos.void');
    Route::get('/sales-backup', [BackupController::class, 'index'])->name('backup.index');
    Route::get('/sales-backup/csv', [BackupController::class, 'csv'])->name('backup.csv');
    Route::get('/sales-backup/{sale}', [BackupController::class, 'show'])->name('backup.show')->whereNumber('sale');
    Route::get('/pos/receipt/{order}', [PosController::class, 'receipt'])->name('pos.receipt')->middleware('perm:pos.sell|pos.void');
    Route::post('/pos/receipt/{order}/buyer', [PosController::class, 'buyer'])->name('pos.buyer')->middleware('perm:pos.sell|pos.void');
    Route::get('/kds', [PosController::class, 'kds'])->name('pos.kds')->middleware('perm:pos.kds');
    Route::get('/kds/feed', [PosController::class, 'kdsFeed'])->name('pos.kds.feed')->middleware('perm:pos.kds');
    Route::post('/kds/{line}/ready', [PosController::class, 'ready'])->name('pos.kds.ready')->middleware('perm:pos.kds');
    Route::post('/kds/order/{order}/ready', [PosController::class, 'orderReady'])->name('pos.kds.order_ready')->middleware('perm:pos.kds');
    // home delivery (branch manager, cashier, online team; riders work from their tasks)
    Route::get('/home-delivery', [DeliveryController::class, 'index'])->name('delivery.index');
    Route::get('/home-delivery/new', [DeliveryController::class, 'create'])->name('delivery.create');
    Route::post('/home-delivery', [DeliveryController::class, 'store'])->name('delivery.store');
    Route::get('/home-delivery/report', [DeliveryController::class, 'report'])->name('delivery.report');
    Route::post('/home-delivery/{order}/{action}', [DeliveryController::class, 'action'])->name('delivery.action')->where('action', 'assign|cash|cancel');
    // QR table ordering: staff side
    Route::get('/table-calls', [TableCallController::class, 'index'])->name('calls.index')->middleware('perm:pos.table_calls');
    Route::get('/table-calls/feed', [TableCallController::class, 'feed'])->name('calls.feed')->middleware('perm:pos.table_calls');
    Route::post('/table-calls/{call}/{what}', [TableCallController::class, 'answer'])->name('calls.answer')->where('what', 'coming|done')->middleware('perm:pos.table_calls');
    Route::get('/qr-codes', [TableCallController::class, 'codes'])->name('qr.codes')->middleware('perm:pos.qr_codes');
    Route::get('/table-waiters', [TableCallController::class, 'waiters'])->name('tables.waiters')->middleware('perm:pos.table_waiters');
    Route::post('/table-waiters', [TableCallController::class, 'saveWaiters'])->name('tables.waiters.save')->middleware('perm:pos.table_waiters');

    // members (owners, partners, vendors, premium) and referral commission
    $M = MemberController::class;
    Route::get('/my-referrals', [$M, 'mine'])->name('members.mine');
    Route::get('/pos/referral', [$M, 'lookup'])->name('pos.referral')->middleware('perm:pos.sell|delivery.order');
    Route::middleware('perm:members.manage')->group(function () use ($M) {
        Route::get('/members', [$M, 'index'])->name('members.index');
        Route::post('/members', [$M, 'store'])->name('members.store');
        Route::post('/members/import', [$M, 'import'])->name('members.import');
        Route::get('/members/template', [$M, 'template'])->name('members.template');
        Route::get('/members/cards', [$M, 'cards'])->name('members.cards');
        Route::get('/members/commission', [$M, 'rules'])->name('members.rules');
        Route::post('/members/commission', [$M, 'saveRules'])->name('members.rules.save');
        Route::post('/members/{member}', [$M, 'update'])->name('members.update')->whereNumber('member');
    });

    // on-duty movement tracking (branch geofence)
    Route::get('/tracking', [TrackingController::class, 'index'])->name('tracking')->middleware('perm:attendance.team_view');
    Route::get('/tracking/feed', [TrackingController::class, 'feed'])->name('tracking.feed')->middleware('perm:attendance.team_view');
    Route::post('/tracking/zone/{location}', [TrackingController::class, 'zone'])->name('tracking.zone')->middleware('perm:attendance.team_view|attendance.manage');

    // fixed assets + barcode labels
    Route::get('/assets', [AssetController::class, 'index'])->name('assets.index')->middleware('perm:assets.view|assets.manage');
    Route::post('/assets', [AssetController::class, 'store'])->name('assets.store')->middleware('perm:assets.manage');
    Route::get('/assets/labels', [AssetController::class, 'labels'])->name('assets.labels')->middleware('perm:assets.view|assets.manage');
    Route::get('/assets/item-labels', [AssetController::class, 'itemLabels'])->name('assets.item_labels')->middleware('perm:inventory.view|inventory.manage|assets.view|assets.manage');
    Route::post('/assets/depreciate', [AssetController::class, 'depreciate'])->name('assets.depreciate')->middleware('perm:assets.manage');
    Route::get('/assets/{asset}', [AssetController::class, 'show'])->name('assets.show')->middleware('perm:assets.view|assets.manage');
    Route::post('/assets/{asset}', [AssetController::class, 'act'])->name('assets.act')->middleware('perm:assets.view|assets.manage');
    Route::post('/qr-codes/{table}/new', [TableCallController::class, 'regenerate'])->name('qr.regenerate')->middleware('perm:pos.qr_codes');
    Route::get('/reports', [ReportsController::class, 'index'])->name('reports.index');
    Route::get('/reports/product-sales', [ReportsController::class, 'products'])->name('reports.products')->middleware('perm:pos.report');
    Route::get('/reports/vat-register', [ReportsController::class, 'vat'])->name('reports.vat')->middleware('perm:pos.report');
    Route::get('/reports/stock-summary', [ReportsController::class, 'stock'])->name('reports.stock')->middleware('perm:inventory.view|reports.management');
    Route::get('/pos/sales-report', [SalesReportController::class, 'index'])->name('pos.sales_report')->middleware('perm:pos.report');
    Route::get('/pos/summary', [PosController::class, 'summary'])->name('pos.summary')->middleware('perm:pos.void|reports.management|acc.view');

    // Accounting (web only)
    Route::middleware('perm:acc.view')->prefix('accounting')->name('acc.')->group(function () {
        Route::get('/', [AccountingController::class, 'index'])->name('index');
        Route::get('/journal', [AccountingController::class, 'journal'])->name('journal');
        Route::get('/journal/{entry}', [AccountingController::class, 'entry'])->name('entry');
        Route::post('/journal', [AccountingController::class, 'post'])->name('post')->middleware('perm:acc.manage');
        Route::get('/expenses', [AccountingController::class, 'expenses'])->name('expenses');
        Route::post('/expenses', [AccountingController::class, 'saveExpense'])->name('expenses.save')->middleware('perm:acc.manage');
        Route::post('/transfer', [AccountingController::class, 'transfer'])->name('transfer')->middleware('perm:acc.manage');
        Route::get('/reports/{report}', [AccountingController::class, 'report'])->name('report');
        Route::post('/periods/close', [AccountingController::class, 'closePeriod'])->name('close')->middleware('perm:acc.manage');
    });
});
