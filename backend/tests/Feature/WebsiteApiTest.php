<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\IdCard;
use App\Models\Location;
use App\Models\ProfileChangeRequest;
use App\Models\SiteClient;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\CardService;
use App\Services\ProfileRequests;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class WebsiteApiTest extends GroupOpsTestCase
{
    private string $siteKey;

    private string $publicKey;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        [, $this->siteKey] = SiteClient::make('Sufra Food website', true);
        [, $this->publicKey] = SiteClient::make('KK Catering website', false);
    }

    private function fresh(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();
    }

    private function site(string $path, ?string $key = null, array $headers = [])
    {
        $this->fresh();

        return $this->getJson('/api'.$path, ['X-Site-Key' => $key ?? $this->siteKey] + $headers);
    }

    private function portal(string $token, string $method, string $path, array $data = [])
    {
        $this->fresh();

        return $this->json($method, '/api'.$path, $data, ['X-Site-Key' => $this->siteKey, 'Authorization' => 'Bearer '.$token]);
    }

    private function signIn(string $code, string $password = '123456', array $headers = [])
    {
        $this->fresh();

        return $this->postJson('/api/portal/login', ['login' => $code, 'password' => $password], ['X-Site-Key' => $this->siteKey] + $headers);
    }

    /** signed in with the first password already changed */
    private function tokenFor(string $code): string
    {
        $token = $this->signIn($code)->assertOk()->json('token');
        $this->portal($token, 'POST', '/portal/password', ['current' => '123456', 'password' => 'Better-pass-91', 'password_confirmation' => 'Better-pass-91'])->assertOk();

        return $token;
    }

    private function hr(): User
    {
        return User::whereHas('role', fn ($q) => $q->where('key', 'hr_manager'))->firstOrFail();
    }

    public function test_site_calls_need_a_key(): void
    {
        $this->site('/site/company', 'wrong')->assertStatus(401);
        $this->fresh();
        $this->getJson('/api/site/brands')->assertStatus(401);
        SiteClient::where('name', 'KK Catering website')->update(['active' => false]);
        $this->site('/site/company', $this->publicKey)->assertStatus(401);
        $this->assertDatabaseMissing('site_clients', ['key_hash' => $this->siteKey]);
    }

    public function test_company_brands_and_branches(): void
    {
        $this->site('/site/company', $this->publicKey)->assertOk()->assertJsonStructure(['name', 'name_bn', 'logo_url', 'address', 'phones', 'email']);
        $kacchi = Brand::where('slug', 'kacchi-khanas')->firstOrFail();
        Location::where('code', 'BR-GUL')->update(['brand_id' => $kacchi->id]);
        $brands = $this->site('/site/brands')->assertOk()->json('data');
        $this->assertCount(5, $brands);
        $this->assertSame(1, $brands[0]['branch_count']);
        $this->assertNotEmpty($brands[0]['logo_url']);
        $all = $this->site('/site/branches')->assertOk()->json('data');
        $this->assertNotContains('WH', array_column($all, 'code'));
        $one = $this->site('/site/branches?brand=kacchi-khanas,deshoj')->assertOk()->json('data');
        $this->assertSame(['BR-GUL'], array_column($one, 'code'));
        $this->assertSame('kacchi-khanas', $one[0]['brand']['slug']);
    }

    public function test_people_show_only_when_approved_and_left_people_vanish(): void
    {
        $u = $this->u('E-2001');
        $p = UserProfile::of($u);
        $this->assertSame([], $this->site('/site/people')->assertOk()->json('data'));
        $p->update(['show_on_website' => true, 'web_group' => 'management', 'work_phone' => '+8801711111111', 'whatsapp' => '+8801711111111']);
        $data = $this->site('/site/people?group=management')->assertOk()->json('data');
        $this->assertSame([$p->slug], array_column($data, 'slug'));
        $this->assertArrayNotHasKey('phone', $data[0]);
        $this->assertArrayNotHasKey('work_phone', $data[0]);
        $this->assertSame([], $this->site('/site/people?group=board')->json('data'));

        $this->site('/site/people/'.$p->slug)->assertNotFound(); // no visiting card yet
        CardService::issue($u, 'VISITING');
        $this->site('/site/people/'.$p->slug)->assertOk()->assertJsonPath('whatsapp', '8801711111111')->assertJsonPath('work_phone', '+8801711111111');
        $p->update(['digital_card' => false]);
        $this->site('/site/people/'.$p->slug)->assertNotFound();

        $u->update(['status' => 'INACTIVE']);
        $this->assertSame([], $this->site('/site/people')->json('data'));
    }

    public function test_card_check(): void
    {
        $u = $this->u('E-2001');
        $card = CardService::issue($u, 'STAFF_ID');
        $this->site('/site/cards/verify/'.$card->code)->assertOk()->assertJsonPath('valid', true)->assertJsonPath('person.name', $u->name)->assertJsonMissingPath('person.phone');
        $this->site('/site/cards/verify/'.str_repeat('a', 24))->assertOk()->assertExactJson(['valid' => false, 'person' => null, 'valid_until' => null]);
        $this->site('/site/cards/verify/'.strtoupper($card->code))->assertOk()->assertJsonPath('valid', false);
        $u->update(['status' => 'INACTIVE']);
        $this->assertSame('CANCELLED', $card->fresh()->status);
        $this->site('/site/cards/verify/'.$card->code)->assertOk()->assertJsonPath('valid', false)->assertJsonPath('person', null);
        for ($i = 0; $i < 30; $i++) {
            $this->site('/site/cards/verify/x', null, ['X-Visitor-IP' => '9.9.9.9']);
        }
        $this->site('/site/cards/verify/x', null, ['X-Visitor-IP' => '9.9.9.9'])->assertStatus(429)->assertHeader('Retry-After');
    }

    public function test_portal_sign_in_forces_a_new_password(): void
    {
        $this->fresh();
        $this->postJson('/api/portal/login', ['login' => 'E-2001', 'password' => '123456'], ['X-Site-Key' => $this->publicKey])->assertStatus(403);
        $res = $this->signIn('E-2001')->assertOk()->assertJsonPath('must_change_password', true)->assertJsonPath('user.code', 'E-2001');
        $token = $res->json('token');
        $this->assertNull($this->u('E-2001')->device_id);
        $this->portal($token, 'GET', '/portal/me')->assertStatus(403);
        $this->portal($token, 'GET', '/payslips')->assertStatus(403);
        $this->portal($token, 'POST', '/portal/password', ['current' => '123456', 'password' => '12345678', 'password_confirmation' => '12345678'])->assertStatus(422);
        $other = $this->signIn('E-2001')->json('token');
        $this->portal($token, 'POST', '/portal/password', ['current' => '123456', 'password' => 'Better-pass-91', 'password_confirmation' => 'Better-pass-91'])->assertOk();
        $this->portal($token, 'GET', '/portal/me')->assertOk()->assertJsonPath('account_type', 'STAFF');
        $this->portal($other, 'GET', '/portal/me')->assertStatus(401); // signed out by the change
        $this->signIn('E-2001', 'Better-pass-91')->assertOk()->assertJsonPath('must_change_password', false);
    }

    public function test_portal_token_opens_only_the_portal_and_expires(): void
    {
        $token = $this->tokenFor('E-2001');
        foreach (['/portal/cards', '/portal/change-requests', '/portal/directory', '/payslips', '/leave', '/attendance/month', '/notifications', '/my-wallet', '/dashboard'] as $path) {
            $this->portal($token, 'GET', $path)->assertOk();
        }
        $this->portal($token, 'GET', '/me')->assertStatus(403);
        $this->portal($token, 'GET', '/home')->assertStatus(403);
        $this->travel(13)->hours();
        $this->portal($token, 'GET', '/portal/me')->assertStatus(401);
    }

    public function test_five_wrong_passwords_lock_for_fifteen_minutes(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->signIn('E-2001', 'nope')->assertStatus(422);
        }
        $this->signIn('E-2001')->assertStatus(429)->assertHeader('Retry-After');
        $this->signIn($this->u('E-2001')->phone)->assertStatus(429); // the same person by phone
        $this->travel(16)->minutes();
        $this->signIn('E-2001')->assertOk();
    }

    public function test_cards_download_reprint_and_lost(): void
    {
        $u = $this->u('E-2001');
        $staff = CardService::issue($u, 'STAFF_ID');
        $visiting = CardService::issue($u, 'VISITING');
        $other = CardService::issue($this->u('E-1002'), 'STAFF_ID');
        $token = $this->tokenFor('E-2001');
        $this->assertCount(2, $this->portal($token, 'GET', '/portal/cards')->assertOk()->json('data'));
        foreach ([$staff, $visiting] as $c) {
            $pdf = $this->portal($token, 'GET', "/portal/cards/{$c->id}/file")->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
            $this->assertStringStartsWith('%PDF', $pdf);
            $this->assertStringContainsString('<svg', $this->portal($token, 'GET', "/portal/cards/{$c->id}/file?format=svg&side=back")->assertOk()->getContent());
        }
        $this->portal($token, 'GET', "/portal/cards/{$other->id}/file")->assertNotFound();
        $this->portal($token, 'POST', "/portal/cards/{$staff->id}/reprint", ['reason' => 'LOST'])->assertCreated()->assertJsonPath('kind', 'REPRINT')->assertJsonPath('status', 'PENDING');
        $this->assertSame('CANCELLED', $staff->fresh()->status);
        $this->portal($token, 'GET', "/portal/cards/{$staff->id}/file")->assertNotFound();
        ProfileRequests::decide(ProfileChangeRequest::latest('id')->first(), true, $this->hr());
        $this->assertSame(1, IdCard::where('user_id', $u->id)->where('type', 'STAFF_ID')->where('status', 'ACTIVE')->count());
    }

    public function test_change_requests_wait_for_hr(): void
    {
        Storage::fake('local');
        $token = $this->tokenFor('E-2001');
        $this->portal($token, 'POST', '/portal/change-requests', ['field' => 'whatsapp', 'value' => '123'])->assertStatus(422);
        $this->portal($token, 'POST', '/portal/change-requests', ['field' => 'whatsapp', 'value' => '01712345678'])->assertCreated()->assertJsonPath('value', '+8801712345678');
        $this->portal($token, 'POST', '/portal/change-requests', ['field' => 'whatsapp', 'value' => '01712345679'])->assertStatus(422);
        $this->assertNull($this->u('E-2001')->profile?->whatsapp);
        ProfileRequests::decide(ProfileChangeRequest::first(), true, $this->hr());
        $this->assertSame('+8801712345678', $this->u('E-2001')->profile->whatsapp);

        $this->fresh();
        $auth = ['X-Site-Key' => $this->siteKey, 'Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->post('/api/portal/change-requests', ['field' => 'portrait', 'file' => UploadedFile::fake()->image('s.jpg', 300, 300)], $auth)->assertStatus(422);
        $this->fresh();
        $this->post('/api/portal/change-requests', ['field' => 'portrait', 'file' => UploadedFile::fake()->image('me.jpg', 700, 700)], $auth)->assertCreated();
        ProfileRequests::decide(ProfileChangeRequest::latest('id')->first(), true, $this->hr());
        $url = $this->portal($token, 'GET', '/portal/me')->assertOk()->json('portrait_url');
        $this->fresh();
        $this->get($url)->assertOk();
        $this->get(strtok($url, '?'))->assertForbidden();
        $card = CardService::issue($this->u('E-2001'), 'STAFF_ID');
        $this->portal($token, 'GET', "/portal/cards/{$card->id}/file")->assertOk();
    }

    public function test_directory_letters_and_erp_link(): void
    {
        $token = $this->tokenFor('E-2001');
        $res = $this->portal($token, 'GET', '/portal/directory')->assertOk();
        $this->assertNotEmpty($res->json('data'));
        $this->assertArrayNotHasKey('phone', $res->json('data.0'));
        $this->assertArrayNotHasKey('basic_salary', $res->json('data.0'));

        $letter = $this->portal($token, 'POST', '/portal/letters', ['to' => "The Manager\nDhaka", 'subject' => 'Supply', 'body' => "Dear Sir,\n\nপ্রিয় মহোদয়।", 'language' => 'bn'])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertMatchesRegularExpression('/^SF-LTR-\d{6}-001$/', $letter->headers->get('X-Letter-Reference'));
        $this->assertStringStartsWith('%PDF', $letter->getContent());

        $url = $this->portal($token, 'POST', '/portal/erp-link')->assertOk()->json('url');
        $this->fresh();
        $this->get($url)->assertRedirect('/');
        $this->assertAuthenticatedAs($this->u('E-2001'), 'web');
        $this->app['auth']->guard('web')->logout();
        $this->fresh();
        $this->get($url)->assertRedirect('/login');

        $this->portal($token, 'POST', '/logout')->assertOk();
        $this->portal($token, 'GET', '/portal/me')->assertStatus(401);
    }

    public function test_ordinary_staff_cannot_write_letters_and_app_tokens_still_work(): void
    {
        $cashier = $this->tokenFor('E-2011');
        $this->portal($cashier, 'POST', '/portal/letters', ['subject' => 'x', 'body' => 'y'])->assertForbidden();
        $this->portal($cashier, 'GET', '/dashboard')->assertForbidden();

        $this->api('E-2002');
        $this->getJson('/api/me')->assertOk();
        $this->getJson('/api/portal/me')->assertStatus(401);
    }

    public function test_hr_screens(): void
    {
        $hr = $this->hr();
        $u = $this->u('E-2001');
        $this->actingAs($hr)->get('/cards')->assertOk()->assertSee($u->name);
        $this->actingAs($hr)->post('/cards/bulk', ['users' => [$u->id], 'type' => 'STAFF_ID', 'action' => 'issue'])->assertRedirect();
        $this->actingAs($hr)->post('/cards/bulk', ['users' => [$u->id], 'type' => 'STAFF_ID', 'action' => 'print'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($hr)->get("/people/{$u->id}/web")->assertOk();
        $this->actingAs($hr)->post("/people/{$u->id}/web", ['title_2' => 'Director', 'whatsapp' => '01712345678', 'show_on_website' => 1, 'web_group' => 'management', 'digital_card' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($u->fresh()->profile->show_on_website);
        $this->actingAs($hr)->get('/cards/requests')->assertOk();
        $this->actingAs($hr)->get('/pad')->assertOk();
        $this->actingAs($this->u('E-2011'))->get('/cards')->assertForbidden();

        $sa = $this->u('SA-0001');
        $this->actingAs($sa)->get('/super/website-keys')->assertOk();
        $this->actingAs($sa)->post('/super/website-keys', ['name' => 'Test', 'portal' => 1])->assertSessionHas('new_key');
        $this->actingAs($sa)->get('/m/brands')->assertOk();
        $this->actingAs($sa)->get('/m/locations/create')->assertOk();
        $this->actingAs($hr)->get('/super/website-keys')->assertForbidden();
    }
}
