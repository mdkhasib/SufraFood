<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Attendance;
use App\Models\Location;
use App\Models\LocationPing;
use App\Models\User;
use App\Services\TrackingService;
use App\Support\Menu;
use Illuminate\Support\Carbon;

/** Branch geofence + movement tracking; demo connection + role switching; every menu page opens for every role. */
class TrackingAndSmokeTest extends GroupOpsTestCase
{
    protected function onDuty(string $code): User
    {
        $u = $this->u($code);
        Attendance::updateOrCreate(['user_id' => $u->id, 'date' => today()->toDateString()], ['location_id' => $u->location_id, 'check_in_at' => now()->subHour(), 'check_out_at' => null, 'status' => 'PRESENT', 'method' => 'SELF']);

        return $u;
    }

    /** a point $m metres north of the branch */
    protected function at(Location $l, float $m): array
    {
        return ['lat' => (float) $l->lat + $m / 111320, 'lng' => (float) $l->lng, 'accuracy' => 10];
    }

    protected function notesFor(int $uid)
    {
        return AppNotification::where('user_id', $uid)->pluck('title');
    }

    public function test_waiter_outside_150_feet_for_15_minutes_tells_the_branch_manager_and_back_again(): void
    {
        $gul = Location::where('code', 'BR-GUL')->firstOrFail();
        $this->assertSame(100, (int) $gul->radius_m); // every branch: a 100 m zone
        $this->assertSame(46, (int) $gul->floor_radius_m);
        $waiter = $this->onDuty('E-2012'); // position "Waiter"
        $this->assertTrue(TrackingService::isFloor($waiter));
        $bm = $this->u('E-2001');

        $this->api('E-2012');
        $this->getJson('/api/me')->assertJsonPath('tracking', true)->assertJsonPath('track_every', 2);
        // 30 m: inside the 46 m floor zone
        $this->postJson('/api/track', $this->at($gul, 30))->assertOk()->assertJsonPath('outside', false);
        // 60 m: outside (150 ft) but not for 15 minutes yet
        $this->postJson('/api/track', $this->at($gul, 60))->assertOk()->assertJsonPath('outside', true)->assertJsonPath('alerted', false);
        $this->travel(16)->minutes();
        $this->postJson('/api/track', $this->at($gul, 80))->assertOk()->assertJsonPath('alerted', true);
        $this->assertTrue($this->notesFor($bm->id)->contains(fn ($t) => str_contains($t, $waiter->name.' is away from')));
        $this->assertTrue($this->notesFor($waiter->manager_id)->contains(fn ($t) => str_contains($t, 'is away from')));
        // only once
        $this->travel(3)->minutes();
        $this->postJson('/api/track', $this->at($gul, 90))->assertOk()->assertJsonPath('alerted', false);
        // a bad fix never counts as away; back inside → "back"
        $this->postJson('/api/track', $this->at($gul, 10))->assertOk()->assertJsonPath('outside', false);
        $this->assertTrue($this->notesFor($bm->id)->contains(fn ($t) => str_contains($t, 'is back at')));
        $this->assertNull($waiter->fresh()->track_away_since);
        $this->assertSame(3, LocationPing::where('user_id', $waiter->id)->count()); // at most one stored point a minute

        // the branch manager sees the live map and the trail
        $this->actingAs($bm)->get(route('tracking'))->assertOk()->assertSee('Live tracking')->assertSee($waiter->name);
        $this->getJson(route('tracking.feed', ['location' => $gul->id, 'user' => $waiter->id]))->assertOk()->assertJsonCount(3, 'trail');
        // checked out → no more tracking
        Attendance::where('user_id', $waiter->id)->update(['check_out_at' => now()]);
        $this->api('E-2012');
        $this->postJson('/api/track', $this->at($gul, 500))->assertOk()->assertJsonPath('tracking', false);
        $this->getJson('/api/me')->assertJsonPath('tracking', false);
    }

    public function test_a_cook_uses_the_100_m_zone_and_an_away_branch_manager_tells_their_boss(): void
    {
        $gul = Location::where('code', 'BR-GUL')->firstOrFail();
        $cook = $this->onDuty('E-2005');
        $this->api('E-2005');
        $this->postJson('/api/track', $this->at($gul, 80))->assertJsonPath('outside', false); // not floor staff: 100 m
        $this->postJson('/api/track', $this->at($gul, 130))->assertJsonPath('outside', true);

        $bm = $this->onDuty('E-2001');
        $this->api('E-2001');
        $this->postJson('/api/track', $this->at($gul, 300));
        $this->travel(16)->minutes();
        $this->postJson('/api/track', $this->at($gul, 300))->assertJsonPath('alerted', true);
        $this->assertTrue($this->notesFor($bm->manager_id)->contains(fn ($t) => str_contains($t, $bm->name.' is away from')));
        $this->assertFalse($this->notesFor($bm->id)->contains(fn ($t) => str_contains($t, 'is away from')));

        // the zone is set per branch (centre, both radii, minutes)
        $this->actingAs($this->u('SA-0001'))->post(route('tracking.zone', $gul), ['lat' => 23.7941, 'lng' => 90.4144, 'radius_m' => 120, 'floor_radius_m' => 50, 'away_minutes' => 10])->assertSessionHas('ok');
        $this->assertSame(10, (int) $gul->fresh()->away_minutes);
        $this->actingAs($this->u('E-2011'))->post(route('tracking.zone', $gul), ['lat' => 1, 'lng' => 1, 'radius_m' => 999, 'floor_radius_m' => 50, 'away_minutes' => 10])->assertForbidden();
        // tracking off → the app stops
        $this->setting('tracking.enabled', 0);
        $this->api('E-2005');
        $this->postJson('/api/track', $this->at($gul, 10))->assertJsonPath('tracking', false);
    }

    public function test_super_admin_demo_connection_and_switch_by_role(): void
    {
        $sa = $this->u('SA-0001');
        $this->actingAs($sa)->get(route('super.demodb'))->assertOk()->assertSee('Demo database connection')->assertSee('Production database');
        // a MySQL demo database that does not answer is refused and not saved
        $this->post(route('super.demodb.connection'), ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 1, 'database' => 'nope', 'username' => 'x', 'password' => 'y'])->assertSessionHas('error');
        $this->assertNull(\App\Support\DemoDb::setting('system.demo_conn'));
        $this->post(route('super.demodb.connection'), ['driver' => 'sqlite'])->assertSessionHas('ok');
        $this->assertStringContainsString('sqlite', (string) \App\Support\DemoDb::setting('system.demo_conn'));
        \App\Support\DemoDb::setSetting('system.demo_conn', null);
        // test any role: the switch list filtered by role
        $this->get(route('profile', ['role' => 'cashier']))->assertOk()->assertSee('E-2011')->assertDontSee('E-2005');
        $this->get(route('profile', ['role' => 'MEMBER']))->assertOk();
    }

    public function test_org_chart_drag_to_report_to_and_team_tasks(): void
    {
        $gm = $this->u('E-1002');
        $this->actingAs($gm)->get(route('org'))->assertOk()->assertSee('draggable="true"', false)->assertSee('Drag a person');
        $cook = $this->u('E-2005');
        $lead = $this->u('E-2004');
        $this->post(route('org.manager', $cook), ['manager_id' => $this->u('E-2003')->id])->assertSessionHas('ok');
        $this->assertSame($this->u('E-2003')->id, $cook->fresh()->manager_id);
        $this->post(route('org.manager', $cook), ['manager_id' => $lead->id])->assertSessionHas('ok');
        // a loop is refused
        $this->post(route('org.manager', $lead), ['manager_id' => $cook->id])->assertSessionHas('error');
    }

    /** every page in the menu opens (no 500) for every kind of user, and the app's GET endpoints answer */
    public function test_every_menu_page_opens_for_every_role(): void
    {
        $this->actingAs($this->u('SA-0001'))->post(route('members.store'), ['name' => 'Smoke Owner', 'mobile' => '01788000001', 'type' => 'OWNER']);
        $codes = ['SA-0001', 'E-1001', 'E-1002', 'E-1010', 'E-1020', 'E-1030', 'E-1031', 'E-1040', 'E-1050', 'E-1060', 'E-1070', 'E-2001', 'E-2002', 'E-2003', 'E-2004', 'E-2008', 'E-2011', 'E-2012', 'E-2018', 'E-2019'];
        $bad = [];
        foreach (array_merge($codes, [User::where('phone', '01788000001')->value('employee_code')]) as $code) {
            $u = $this->u($code);
            $this->app['auth']->forgetGuards();
            $this->actingAs($u);
            $urls = ['/', route('profile'), route('notifications')];
            foreach (Menu::for($u) as $items) {
                foreach ($items as $i) {
                    $urls[] = Menu::url($i[1]);
                }
            }
            foreach (array_unique($urls) as $url) {
                $res = $this->get($url);
                if ($res->status() >= 500) {
                    $bad[] = $code.' '.$url.' → '.$res->status().' '.mb_substr(strip_tags((string) $res->exception?->getMessage()), 0, 200);
                }
            }
            // the app
            $this->app['auth']->forgetGuards();
            $this->api($code);
            foreach (['/me', '/home', '/notifications', '/my-wallet'] as $p) {
                $res = $this->getJson('/api'.$p);
                if ($res->status() >= 500) {
                    $bad[] = $code.' api'.$p.' → '.$res->status().' '.mb_substr((string) $res->exception?->getMessage(), 0, 200);
                }
            }
        }
        $this->assertSame([], $bad, implode("\n", $bad));
    }
}
