<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Services\AccountSwitch;

/** Super Admin switches into demo accounts to test them (web session and app token) and comes back. */
class AccountSwitchTest extends GroupOpsTestCase
{
    public function test_super_admin_switches_on_the_web_and_comes_back(): void
    {
        $sa = $this->u('SA-0001');
        $cashier = $this->u('E-2011');

        $this->actingAs($sa)->get(route('profile'))->assertOk()->assertSee('Switch to another account')->assertSee('E-2011')->assertSee('Cashier (POS)');
        $this->get(route('super.demo'))->assertOk()->assertSee(route('super.switch', $cashier), false);

        $this->post(route('super.switch', $cashier))->assertRedirect('/');
        $this->assertAuthenticatedAs($cashier);
        $this->get(route('home'))->assertOk()->assertSee('Test mode: you are using')->assertSee('Back to Super Admin');
        // the cashier's view: no Super Admin pages
        $this->get(route('super.demo'))->assertForbidden();
        $this->assertTrue(AuditLog::where('action', 'auth.switch')->exists());

        $this->post(route('switch.back'))->assertRedirect(route('profile'));
        $this->assertAuthenticatedAs($sa->fresh());
        $this->get(route('home'))->assertOk()->assertDontSee('Test mode: you are using');
    }

    public function test_only_the_super_admin_can_switch(): void
    {
        $md = $this->u('E-1001');
        $this->actingAs($md)->post(route('super.switch', $this->u('E-2008')))->assertForbidden();
        $this->assertAuthenticatedAs($md);
        // without a switch in the session, "back" does nothing
        $this->post(route('switch.back'))->assertForbidden();
        $this->assertAuthenticatedAs($md);
        $this->actingAs($md)->get(route('profile'))->assertOk()->assertDontSee('Switch to another account');

        // nobody switches into the Super Admin or an inactive account
        $sa = $this->u('SA-0001');
        $this->assertFalse(AccountSwitch::allowed($sa, $sa));
        $w = $this->u('E-2008');
        $w->update(['status' => 'INACTIVE']);
        $this->actingAs($sa)->post(route('super.switch', $w))->assertForbidden();
    }

    public function test_app_switch_token_and_back(): void
    {
        $sa = $this->u('SA-0001');
        $adminToken = $sa->createToken('mobile')->plainTextToken;

        $list = $this->withToken($adminToken)->getJson('/api/switch-accounts')->assertOk()->json();
        $this->assertSame('E-1001', $list[0]['employee_code']); // key accounts first
        $this->assertNotContains('SA-0001', array_column($list, 'employee_code'));
        $this->withToken($adminToken)->getJson('/api/switch-accounts?q=E-2011')->assertOk()->assertJsonPath('0.key', 'Cashier (POS)');

        $cashier = $this->u('E-2011');
        $res = $this->withToken($adminToken)->postJson('/api/switch-accounts/'.$cashier->id)->assertOk()
            ->assertJsonPath('user.employee_code', 'E-2011')->assertJsonPath('user.switched_by.employee_code', 'SA-0001');
        $token = $res->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('employee_code', 'E-2011')->assertJsonPath('switched_by.employee_code', 'SA-0001');
        // the switched token cannot switch again (it is the cashier now)
        $this->withToken($token)->getJson('/api/switch-accounts')->assertForbidden();
        // back: the app drops the switch token and uses the admin's own again
        $this->withToken($token)->postJson('/api/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($adminToken)->getJson('/api/me')->assertOk()->assertJsonPath('employee_code', 'SA-0001')->assertJsonPath('switched_by', null);

        // a normal login token has no switch info; others cannot switch
        $this->app['auth']->forgetGuards();
        $w = $this->u('E-2008')->createToken('mobile')->plainTextToken;
        $this->withToken($w)->postJson('/api/switch-accounts/'.$cashier->id)->assertForbidden();
    }
}
