<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\BizException;
use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\IdCard;
use App\Models\Location;
use App\Models\ProfileChangeRequest;
use App\Models\SiteClient;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Audit;
use App\Services\CardArt;
use App\Services\CardService;
use App\Services\LetterPad;
use App\Services\ProfileRequests;
use App\Services\SiteRefresh;
use App\Support\DemoDb;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** ID and visiting cards, what people show on the websites, their change requests, and the websites' keys. */
class WebsiteController extends Controller
{
    private function mayEdit(User $u): bool
    {
        return $u->hasPerm('cards.manage') || $u->hasPerm('hr.employees') || $u->hasPerm('site.publish');
    }

    // ---------- cards ----------
    public function cards(Request $r)
    {
        $q = trim((string) $r->query('q'));
        $people = User::with(['role', 'location', 'profile', 'cards' => fn ($c) => $c->where('status', 'ACTIVE')])
            ->where('status', 'ACTIVE')->where('is_super_admin', false)
            ->when($q !== '', fn ($x) => $x->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('employee_code', 'like', "%$q%")->orWhere('position', 'like', "%$q%")))
            ->when($r->query('location_id'), fn ($x, $l) => $x->where('location_id', $l))
            ->orderBy('employee_code')->paginate(40)->withQueryString();

        return view('website.cards', ['people' => $people, 'locations' => Location::orderBy('name')->pluck('name', 'id'),
            'waiting' => ProfileChangeRequest::where('status', 'PENDING')->count()]);
    }

    public function bulk(Request $r, CardArt $art)
    {
        $data = $r->validate(['users' => 'required|array|max:100', 'users.*' => 'integer', 'type' => 'required|in:STAFF_ID,VISITING,MEMBER', 'action' => 'required|in:issue,print']);
        $users = User::whereIn('id', $data['users'])->orderBy('employee_code')->get();
        if ($data['action'] === 'issue') {
            $done = 0;
            $skipped = [];
            foreach ($users as $u) {
                if ($why = CardService::refusal($u, $data['type'])) {
                    $skipped[] = $u->employee_code.': '.$why;
                } else {
                    CardService::issue($u, $data['type'], $r->user());
                    $done++;
                }
            }

            return back()->with('ok', $done.' card(s) issued.')->with('error', $skipped ? implode(' · ', array_slice($skipped, 0, 5)) : null);
        }
        $cards = IdCard::with('user.profile.brand', 'user.department', 'user.role')->whereIn('user_id', $users->pluck('id'))->where('type', $data['type'])->where('status', 'ACTIVE')->get()
            ->filter(fn (IdCard $c) => $c->isValid())->sortBy('number')->values();
        if ($cards->isEmpty()) {
            return back()->with('error', 'None of the people you ticked has an active card of that type. Issue the cards first.');
        }
        @set_time_limit(300);
        Audit::log('card.print', null, null, ['type' => $data['type'], 'count' => $cards->count()]);

        return response($art->pdf($cards), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="cards-'.strtolower($data['type']).'-'.now()->format('Ymd-Hi').'.pdf"']);
    }

    public function cancel(Request $r, IdCard $card)
    {
        $r->validate(['reason' => 'nullable|string|max:200']);
        CardService::cancel($card, $r->input('reason') ?: 'Cancelled by HR', $r->user());

        return back()->with('ok', 'Card cancelled. Its QR code now says "not valid".');
    }

    public function preview(IdCard $card, string $side, CardArt $art)
    {
        return response($art->svg($card, $side), 200, ['Content-Type' => 'image/svg+xml', 'Cache-Control' => 'no-store']);
    }

    public function download(IdCard $card, CardArt $art)
    {
        abort_unless($card->isValid(), 404);
        Audit::log('card.download', $card);

        return response($art->pdf([$card]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.strtolower($card->type).'-'.$card->number.'.pdf"']);
    }

    // ---------- one person's cards and website profile ----------
    public function person(Request $r, User $user)
    {
        abort_unless($this->mayEdit($r->user()) && ! $user->is_super_admin, 403);
        $p = UserProfile::of($user);

        return view('website.person', ['person' => $user->load('role', 'location', 'department'), 'p' => $p, 'brands' => Brand::orderBy('sort')->pluck('name', 'id'),
            'cards' => IdCard::where('user_id', $user->id)->latest('id')->limit(12)->get(),
            'portraitUrl' => $p->portrait ? URL::temporarySignedRoute('site.portrait', now()->addMinutes(30), ['profile' => $p->id, 'v' => substr(md5($p->portrait), 0, 8)]) : null,
            'digitalUrl' => CardArt::digitalUrl($p)]);
    }

    public function savePerson(Request $r, User $user)
    {
        $me = $r->user();
        abort_unless($this->mayEdit($me) && ! $user->is_super_admin, 403);
        $data = $r->validate([
            'title_2' => 'nullable|string|max:120', 'brand_id' => 'nullable|exists:brands,id', 'work_phone' => 'nullable|string|max:20', 'whatsapp' => 'nullable|string|max:20',
            'work_email' => 'nullable|email|max:190', 'blood_group' => 'nullable|in:'.implode(',', UserProfile::BLOOD), 'bio' => 'nullable|string|max:2000', 'bio_bn' => 'nullable|string|max:2000',
            'web_group' => 'nullable|in:'.implode(',', array_keys(UserProfile::GROUPS)), 'sort' => 'nullable|integer|min:0|max:100000',
            'portrait' => 'nullable|image|mimes:jpg,jpeg,png|max:6144|dimensions:min_width=600,min_height=600',
        ], ['portrait.dimensions' => 'The photo must be at least 600 x 600.']);
        foreach (['work_phone', 'whatsapp'] as $f) {
            if (! empty($data[$f])) {
                $data[$f] = UserProfile::mobile($data[$f]) ?? throw new BizException('Work phone and WhatsApp must be Bangladeshi mobile numbers, e.g. 01712345678.');
            }
        }
        $p = UserProfile::of($user);
        unset($data['portrait']);
        $data['digital_card'] = $r->boolean('digital_card');
        $data['sort'] = (int) ($data['sort'] ?? 0);
        if ($me->hasPerm('site.publish')) {
            $data['show_on_website'] = $r->boolean('show_on_website');
            if ($data['show_on_website'] && empty($data['web_group'])) {
                throw new BizException('Choose the group this person appears in on the website.');
            }
        } else {
            unset($data['web_group'], $data['sort']);
        }
        if ($r->hasFile('portrait')) {
            $data['portrait'] = $r->file('portrait')->store('portraits', 'local');
        } elseif ($r->boolean('portrait__remove')) {
            $data['portrait'] = null;
        }
        $before = $p->toArray();
        $p->update($data);
        Audit::log('profile.web', $p, $before, $p->toArray());

        return back()->with('ok', 'Saved');
    }

    public function issue(Request $r, User $user)
    {
        $data = $r->validate(['type' => 'required|in:STAFF_ID,VISITING,MEMBER']);
        CardService::issue($user, $data['type'], $r->user());

        return back()->with('ok', 'Card issued.');
    }

    // ---------- change requests ----------
    public function requests()
    {
        $list = ProfileChangeRequest::with('user.profile', 'card')->orderByRaw("status = 'PENDING' desc")->latest('id')->paginate(30);

        return view('website.requests', ['list' => $list]);
    }

    public function requestPhoto(ProfileChangeRequest $req)
    {
        abort_unless($req->file && Storage::disk('local')->exists($req->file), 404);

        return Storage::disk('local')->response($req->file);
    }

    public function decide(Request $r, ProfileChangeRequest $req)
    {
        $r->validate(['decision' => 'required|in:approve,reject', 'note' => 'nullable|string|max:290']);
        ProfileRequests::decide($req, $r->input('decision') === 'approve', $r->user(), $r->input('note'));

        return back()->with('ok', 'Answered');
    }

    // ---------- the pad ----------
    public function pad()
    {
        return response(LetterPad::pdf(), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="sufra-pad-a4.pdf"']);
    }

    // ---------- website keys (Super Admin) ----------
    public function keys()
    {
        abort_if(DemoDb::active(), 403, 'Website keys belong to the live database.');

        return view('website.keys', ['clients' => SiteClient::orderBy('name')->get()]);
    }

    public function saveKey(Request $r)
    {
        abort_if(DemoDb::active(), 403);
        $data = $r->validate(['name' => 'required|string|max:80', 'refresh_url' => 'nullable|url:http,https|max:250']);
        [$client, $key] = SiteClient::make($data['name'], $r->boolean('portal'), $data['refresh_url'] ?? null);
        Audit::log('site.key.created', $client, null, ['name' => $client->name]);

        return back()->with('new_key', ['name' => $client->name, 'key' => $key, 'secret' => $client->refreshSecret()]);
    }

    public function updateKey(Request $r, SiteClient $client)
    {
        abort_if(DemoDb::active(), 403);
        $action = $r->validate(['action' => 'required|in:rotate,toggle,refresh'])['action'];
        if ($action === 'rotate') {
            $key = $client->newKey();
            Audit::log('site.key.replaced', $client);

            return back()->with('new_key', ['name' => $client->name, 'key' => $key, 'secret' => null]);
        }
        if ($action === 'refresh') {
            SiteRefresh::send('all');

            return back()->with('ok', 'Sent.');
        }
        $client->update(['active' => ! $client->active]);
        Audit::log('site.key.'.($client->active ? 'on' : 'off'), $client);

        return back()->with('ok', $client->active ? 'The key works again.' : 'The key is switched off.');
    }

    // ---------- portal → ERP ----------
    public function portalLink(Request $r, string $token)
    {
        DemoDb::use(false);
        $id = Cache::pull('erp-link:'.hash('sha256', $token));
        $user = $id ? User::find($id) : null;
        if (! $user || $user->status !== 'ACTIVE' || $user->is_super_admin || $user->isMember()) {
            return redirect('/login')->with('error', 'That link has expired. Sign in here.');
        }
        $r->session()->forget(['db', 'switched_from']);
        Auth::guard('web')->login($user);
        $r->session()->regenerate();
        Audit::log('auth.login.portal_link', $user);

        return redirect('/');
    }
}
