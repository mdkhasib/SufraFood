<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\IdCard;
use App\Models\Location;
use App\Models\UserProfile;
use App\Services\CardArt;
use App\Support\Brand as Company;
use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/** Public information for the websites. Site key only; nobody is signed in. */
class SiteController extends Controller
{
    public function company()
    {
        $v = fn (string $k) => trim((string) Features::setting($k)) ?: null;

        return [
            'name' => Company::name(), 'name_bn' => $v('company.name_bn'), 'tagline' => $v('company.tagline'), 'logo_url' => Company::logoUrl(),
            'address' => $v('company.address'), 'phones' => array_values(array_filter(array_map('trim', preg_split('/[,;\/]+/', (string) $v('company.phone'))))),
            'email' => $v('company.email'),
        ];
    }

    public function brands()
    {
        return ['data' => Brand::where('active', true)->withCount('branches')->orderBy('sort')->orderBy('name')->get()->map(fn (Brand $b) => [
            'slug' => $b->slug, 'name' => $b->name, 'name_bn' => $b->name_bn, 'logo_url' => $b->logoUrl(), 'color' => $b->color,
            'website' => $b->website, 'branch_count' => $b->branches_count, 'sort' => $b->sort,
        ])->values()];
    }

    public function branches(Request $r)
    {
        $r->validate(['brand' => 'nullable|string|max:200']);
        $q = Location::with('brand')->where('type', 'BRANCH')->where('active', true)->orderBy('name');
        if ($r->filled('brand')) {
            // "a,b" asks for more than one brand in one call
            $slugs = array_filter(explode(',', $r->query('brand')));
            $q->whereHas('brand', fn ($b) => $b->whereIn('slug', $slugs));
        }

        return ['data' => $q->get()->map(fn (Location $l) => [
            'code' => $l->code, 'name' => $l->name, 'name_bn' => $l->name_bn, 'brand' => $l->brand?->ref(), 'address' => $l->address, 'phone' => $l->phone,
            'lat' => $l->lat === null ? null : (float) $l->lat, 'lng' => $l->lng === null ? null : (float) $l->lng,
        ])->values()];
    }

    private function profiles()
    {
        return UserProfile::with(['user.location.brand', 'user.role', 'brand'])
            ->whereHas('user', fn ($u) => $u->where('status', 'ACTIVE')->where('is_super_admin', false));
    }

    private function portraitUrl(UserProfile $p, \DateTimeInterface $until): ?string
    {
        return $p->portrait ? URL::temporarySignedRoute('site.portrait', $until, ['profile' => $p->id, 'v' => substr(md5($p->portrait), 0, 8)]) : null;
    }

    private function brandOf(UserProfile $p): ?Brand
    {
        return $p->brand ?? $p->user->location?->brand;
    }

    private function person(UserProfile $p): array
    {
        return ['slug' => $p->slug, 'name' => $p->user->name, 'name_bn' => $p->user->name_bn, 'title' => (string) ($p->user->position ?: $p->user->role?->name),
            'title_2' => $p->title_2, 'brand' => $this->brandOf($p)?->ref()];
    }

    public function people(Request $r)
    {
        $r->validate(['group' => 'nullable|in:board,management,brand_lead', 'brand' => 'nullable|string|max:200']);
        $list = $this->profiles()->where('show_on_website', true)->whereNotNull('web_group')
            ->when($r->query('group'), fn ($q, $g) => $q->where('web_group', $g))->orderBy('sort')->orderBy('id')->get();
        if ($r->filled('brand')) {
            $slugs = array_filter(explode(',', $r->query('brand')));
            $list = $list->filter(fn (UserProfile $p) => in_array($this->brandOf($p)?->slug, $slugs, true));
        }

        return ['data' => $list->map(fn (UserProfile $p) => $this->person($p) + [
            'group' => $p->web_group, 'portrait_url' => $this->portraitUrl($p, now()->addDays(7)),
            'bio' => $p->bio, 'bio_bn' => $p->bio_bn, 'sort' => $p->sort,
        ])->values()];
    }

    public function digitalCard(string $slug)
    {
        $p = $this->profiles()->where('slug', $slug)->where('digital_card', true)->first();
        $card = $p ? IdCard::where('user_id', $p->user_id)->where('type', 'VISITING')->where('status', 'ACTIVE')->latest('id')->first() : null;
        abort_unless($card && $card->state() === 'ACTIVE', 404, 'No digital card.');
        $brand = $this->brandOf($p);

        return $this->person($p) + [
            'portrait_url' => $this->portraitUrl($p, now()->addDays(7)), 'work_phone' => $p->work_phone,
            'whatsapp' => $p->whatsapp ? ltrim($p->whatsapp, '+') : null, 'work_email' => $p->work_email,
            'website' => $brand?->website ?: (Features::setting('web.url') ?: null),
        ];
    }

    public function verify(Request $r, string $code)
    {
        // every visitor comes through the same website server: count the visitor the website names
        $who = 'card-check:'.sha1((string) ($r->header('X-Visitor-IP') ?: $r->ip()));
        if (RateLimiter::tooManyAttempts($who, 30)) {
            return response()->json(['message' => 'Too many checks. Try again in a minute.'], 429)->header('Retry-After', RateLimiter::availableIn($who));
        }
        RateLimiter::hit($who, 60);

        $card = preg_match('/^[A-Za-z0-9]{24}$/', $code) ? IdCard::with('user.profile.brand', 'user.location.brand', 'user.role')->where('code', $code)->first() : null;
        // a code is compared without regard to letter case by MySQL: insist on the exact one
        if ($card && ! hash_equals($card->code, $code)) {
            $card = null;
        }
        if (! $card || ! $card->isValid()) {
            return response()->json(['valid' => false, 'person' => null, 'valid_until' => null])->header('Cache-Control', 'no-store');
        }
        $u = $card->user;
        $p = $u->profile;
        $title = $card->type === 'MEMBER' ? (\App\Services\MemberService::typeName($u->member_type).' member') : (string) ($u->position ?: $u->role?->name);

        return response()->json(['valid' => true, 'person' => [
            'name' => $u->name, 'title' => $title, 'brand' => ($p?->brand ?? $u->location?->brand)?->name,
            'photo_url' => $p ? $this->portraitUrl($p, now()->addMinutes(10)) : null,
        ], 'valid_until' => $card->valid_until?->toDateString()])->header('Cache-Control', 'no-store');
    }

    /** the picture behind portrait_url: only with the signature the API put on it */
    public function portrait(UserProfile $profile)
    {
        abort_unless($profile->portrait && Storage::disk('local')->exists($profile->portrait), 404);

        return Storage::disk('local')->response($profile->portrait, null, ['Cache-Control' => 'private, max-age=600']);
    }
}
