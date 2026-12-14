<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\BizException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\PortalToken;
use App\Models\IdCard;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Audit;
use App\Services\CardArt;
use App\Services\CardService;
use App\Services\LetterPad;
use App\Services\ProfileRequests;
use App\Services\StaffMealService;
use App\Services\WalletService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/** The signed-in person, as the website portal sees them. */
class PortalController extends Controller
{
    private const HOURS = 12;

    private const TRIES = 5;

    private const LOCK_SECONDS = 900;

    public function login(Request $r)
    {
        $data = $r->validate(['login' => 'required|string|max:60', 'password' => 'required|string|max:200']);
        $user = User::findForLogin($data['login']);
        // "E-2008", "e2008" and the mobile number are one person: count their wrong tries together
        $keys = ['portal-login:'.sha1($user ? 'u'.$user->id : mb_strtolower(trim($data['login'])))];
        if ($ip = $r->header('X-Visitor-IP')) {
            $keys[] = 'portal-ip:'.sha1($ip);
        }
        foreach ($keys as $key) {
            if (($until = (int) Cache::get($key.':lock')) > time()) {
                return response()->json(['message' => 'Too many wrong tries. Try again in '.ceil(($until - time()) / 60).' minutes.'], 429)->header('Retry-After', $until - time());
            }
        }
        if (! $user || ! Hash::check($data['password'], $user->password) || $user->status !== 'ACTIVE') {
            foreach ($keys as $key) {
                RateLimiter::hit($key, self::LOCK_SECONDS);
                if (RateLimiter::attempts($key) >= self::TRIES) {
                    Cache::put($key.':lock', time() + self::LOCK_SECONDS, self::LOCK_SECONDS);
                    RateLimiter::clear($key);
                }
            }

            return response()->json(['message' => 'Wrong employee ID / mobile number or password.', 'errors' => ['login' => ['Wrong employee ID / mobile number or password.']]], 422);
        }
        RateLimiter::clear($keys[0]);

        if (! $user->must_change_password && $this->weak($user, $data['password'])) {
            $user->forceFill(['must_change_password' => true])->saveQuietly();
        }
        $user->tokens()->where('name', PortalToken::NAME)->where('expires_at', '<', now())->delete();
        $expires = now()->addHours(self::HOURS);
        $token = $user->createToken(PortalToken::NAME, ['*'], $expires)->plainTextToken;
        auth()->setUser($user);
        Audit::log('auth.login.portal', $user);

        return ['token' => $token, 'expires_at' => $expires->toIso8601String(), 'must_change_password' => (bool) $user->must_change_password, 'user' => $this->profileOf($user)];
    }

    /** a first password anyone could guess */
    private function weak(User $u, string $password): bool
    {
        $phone = preg_replace('/\D/', '', (string) $u->phone);

        return mb_strlen($password) < 8 || in_array(strtolower($password), ['123456', '12345678', 'password', strtolower($u->employee_code), substr($phone, -6), $phone], true);
    }

    public function password(Request $r)
    {
        $data = $r->validate(['current' => 'required|string', 'password' => 'required|string|min:8|max:200|confirmed']);
        $u = $r->user();
        if (! Hash::check($data['current'], $u->password)) {
            throw new BizException('Your current password is wrong.');
        }
        if ($data['password'] === $data['current'] || $this->weak($u, $data['password'])) {
            throw new BizException('Choose a password that is harder to guess.');
        }
        $u->forceFill(['password' => Hash::make($data['password']), 'must_change_password' => false])->save();
        $u->tokens()->where('name', PortalToken::NAME)->where('id', '!=', $u->currentAccessToken()->id)->delete();
        Audit::log('auth.password.portal', $u);

        return ['message' => 'Password changed.'];
    }

    public function me(Request $r)
    {
        return $this->profileOf($r->user());
    }

    private function profileOf(User $u): array
    {
        $u->loadMissing('role', 'department', 'location.brand', 'manager', 'profile.brand');
        $p = $u->profile;
        $member = $u->isMember();
        $can = array_keys(array_filter([
            'cards' => true,
            'pad' => $u->hasPerm('letters.create'),
            'directory' => ! $member && ($u->isGroupWide() || ($u->role?->scope ?? 'SELF') !== 'SELF'),
            'payslips' => ! $member && $u->hasPerm('payroll.view_own'),
            'leave' => ! $member && $u->hasPerm('leave.request'),
            'attendance' => ! $member && $u->hasPerm('attendance.self'),
            'member' => (bool) $u->member_type,
            'wallet' => $member || WalletService::on() || StaffMealService::allowance($u) > 0,
            'dashboard' => ! $member && $u->hasPerm('reports.management'),
            'erp' => ! $member && ! $u->is_super_admin,
        ]));

        return [
            'id' => $u->id, 'code' => $u->employee_code, 'name' => $u->name, 'name_bn' => $u->name_bn, 'title' => $u->position, 'title_2' => $p?->title_2,
            'department' => $u->department?->name, 'location' => $u->location?->name, 'brand' => ($p?->brand ?? $u->location?->brand)?->ref(),
            'role_key' => $u->role?->key, 'account_type' => $member ? 'MEMBER' : 'STAFF', 'member_type' => $u->member_type, 'manager' => $u->manager?->name,
            'work_phone' => $p?->work_phone, 'whatsapp' => $p?->whatsapp, 'work_email' => $p?->work_email, 'blood_group' => $p?->blood_group,
            'portrait_url' => $p?->portrait ? URL::temporarySignedRoute('site.portrait', now()->addHours(self::HOURS), ['profile' => $p->id, 'v' => substr(md5($p->portrait), 0, 8)]) : null,
            'joined_at' => $u->joined_at ? \Illuminate\Support\Carbon::parse($u->joined_at)->toDateString() : null,
            'language' => $u->language === 'bn' ? 'bn' : 'en', 'can' => $can,
        ];
    }

    private function cardRow(IdCard $c, ?UserProfile $p): array
    {
        return ['id' => $c->id, 'type' => $c->type, 'number' => $c->number, 'status' => $c->state(), 'issued_at' => $c->issued_at?->toDateString(),
            'valid_until' => $c->valid_until?->toDateString(), 'verify_url' => CardArt::verifyUrl($c),
            'digital_url' => $c->type === 'VISITING' && $p && $p->digital_card ? CardArt::digitalUrl($p) : null];
    }

    public function cards(Request $r)
    {
        $u = $r->user();

        return ['data' => IdCard::where('user_id', $u->id)->orderByRaw("status = 'ACTIVE' desc")->latest('id')->limit(30)->get()
            ->map(fn (IdCard $c) => $this->cardRow($c, $u->profile))->values()];
    }

    private function ownCard(Request $r, int $id): IdCard
    {
        $card = IdCard::where('user_id', $r->user()->id)->find($id);
        abort_unless($card, 404, 'Card not found.');

        return $card;
    }

    public function cardFile(Request $r, int $id, CardArt $art)
    {
        $r->validate(['format' => 'nullable|in:pdf,svg', 'side' => 'nullable|in:front,back']);
        $card = $this->ownCard($r, $id);
        abort_unless($card->isValid(), 404, 'Card not found.');
        $format = $r->query('format', 'pdf');
        Audit::log('card.download', $card, null, ['format' => $format]);
        $name = strtolower(str_replace('_', '-', $card->type)).'-'.$card->number;
        if ($format === 'svg') {
            $side = $r->query('side', 'front');

            return response($art->svg($card, $side), 200, ['Content-Type' => 'image/svg+xml', 'Content-Disposition' => 'attachment; filename="'.$name.'-'.$side.'.svg"', 'Cache-Control' => 'no-store']);
        }

        return response($art->pdf([$card]), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$name.'.pdf"', 'Cache-Control' => 'no-store']);
    }

    private function requestRow(ProfileChangeRequest $q): array
    {
        return ['id' => $q->id, 'kind' => $q->kind, 'field' => $q->field, 'value' => $q->value, 'status' => $q->status, 'note' => $q->note, 'created_at' => $q->created_at->toIso8601String()];
    }

    public function reprint(Request $r, int $id)
    {
        $data = $r->validate(['reason' => 'required|in:LOST,DAMAGED,DETAILS_CHANGED', 'note' => 'nullable|string|max:300']);
        $u = $r->user();
        $card = $this->ownCard($r, $id);
        if (ProfileChangeRequest::where('user_id', $u->id)->where('kind', 'REPRINT')->where('status', 'PENDING')->whereHas('card', fn ($q) => $q->where('type', $card->type))->exists()) {
            throw new BizException('You already asked for a new print of this card.');
        }
        if ($card->status !== 'ACTIVE' && $data['reason'] !== 'LOST') {
            throw new BizException('This card is already cancelled.');
        }
        if ($data['reason'] === 'LOST') {
            CardService::cancel($card, 'Reported lost by the holder', $u);
        }
        $req = ProfileRequests::create($u, ['kind' => 'REPRINT', 'value' => $data['reason'], 'request_note' => $data['note'] ?? null, 'id_card_id' => $card->id]);

        return response()->json($this->requestRow($req), 201);
    }

    public function changeRequests(Request $r)
    {
        return ['data' => ProfileChangeRequest::where('user_id', $r->user()->id)->latest('id')->limit(50)->get()->map(fn ($q) => $this->requestRow($q))->values()];
    }

    public function createChangeRequest(Request $r)
    {
        $data = $r->validate([
            'field' => 'required|in:'.implode(',', array_keys(ProfileChangeRequest::FIELDS)),
            'value' => 'required_unless:field,portrait|nullable|string|max:190',
            'file' => 'required_if:field,portrait|nullable|file|image|mimes:jpg,jpeg,png|max:6144|dimensions:min_width=600,min_height=600',
        ], ['file.dimensions' => 'The photo must be at least 600 x 600.']);
        $u = $r->user();
        $field = $data['field'];
        if (ProfileChangeRequest::where('user_id', $u->id)->where('field', $field)->where('status', 'PENDING')->exists()) {
            throw new BizException('You already have a request waiting for this.');
        }
        $row = ['kind' => 'DETAIL', 'field' => $field];
        if ($field === 'portrait') {
            $row['file'] = $r->file('file')->store('portraits', 'local');
        } else {
            $row['value'] = ProfileRequests::clean($field, $data['value']);
        }

        return response()->json($this->requestRow(ProfileRequests::create($u, $row)), 201);
    }

    public function directory(Request $r)
    {
        $r->validate(['q' => 'nullable|string|max:60', 'brand' => 'nullable|string|max:60', 'page' => 'nullable|integer|min:1']);
        $u = $r->user();
        abort_if($u->isMember(), 403, 'The staff directory is for staff.');
        $term = trim((string) $r->query('q'));
        $brand = $r->query('brand');
        $page = User::with('department', 'location.brand', 'profile.brand', 'role')
            ->whereIn('id', $u->scopedUserIds())->where('status', 'ACTIVE')->where('account_type', 'STAFF')->where('is_super_admin', false)
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%$term%")->orWhere('name_bn', 'like', "%$term%")->orWhere('employee_code', 'like', "%$term%")->orWhere('position', 'like', "%$term%")))
            ->when($brand, fn ($q) => $q->where(fn ($w) => $w->whereHas('profile.brand', fn ($b) => $b->where('slug', $brand))
                ->orWhere(fn ($o) => $o->whereDoesntHave('profile.brand')->whereHas('location.brand', fn ($b) => $b->where('slug', $brand)))))
            ->orderBy('name')->paginate(30);

        return ['data' => collect($page->items())->map(fn (User $x) => [
            'code' => $x->employee_code, 'name' => $x->name, 'name_bn' => $x->name_bn, 'title' => $x->position ?: $x->role?->name,
            'department' => $x->department?->name, 'location' => $x->location?->name, 'brand' => ($x->profile?->brand ?? $x->location?->brand)?->name,
            'work_phone' => $x->profile?->work_phone, 'work_email' => $x->profile?->work_email,
        ])->values(), 'page' => $page->currentPage(), 'pages' => max(1, $page->lastPage())];
    }

    public function letter(Request $r)
    {
        $u = $r->user();
        abort_unless($u->hasPerm('letters.create'), 403, 'You may not write letters on the company pad.');
        $data = $r->validate(['to' => 'nullable|string|max:500', 'subject' => 'required|string|max:190', 'body' => 'required|string|max:20000', 'language' => 'nullable|in:en,bn']);
        [$letter, $pdf] = LetterPad::write($u, $data['subject'], $data['body'], $data['to'] ?? null, $data['language'] ?? 'en');

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$letter->reference.'.pdf"',
            'X-Letter-Reference' => $letter->reference, 'Cache-Control' => 'no-store']);
    }

    public function erpLink(Request $r)
    {
        $u = $r->user();
        // a website must never be a way into the Super Admin account
        abort_if($u->is_super_admin || $u->isMember(), 403, 'Sign in to the ERP directly.');
        $token = Str::random(48);
        Cache::put('erp-link:'.hash('sha256', $token), $u->id, 60);
        Audit::log('auth.erp_link', $u);

        return ['url' => url('/portal-link/'.$token), 'expires_at' => now()->addSeconds(60)->toIso8601String()];
    }
}
