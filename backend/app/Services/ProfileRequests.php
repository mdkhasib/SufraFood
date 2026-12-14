<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\ProfileChangeRequest;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What a person asks HR to change from the portal. Nothing changes until HR approves. */
class ProfileRequests
{
    /** the value as it will be stored, or a plain reason why it cannot be */
    public static function clean(string $field, ?string $value): string
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw new BizException('Give the new value.');
        }
        if (in_array($field, ['work_phone', 'whatsapp'], true)) {
            return UserProfile::mobile($value) ?? throw new BizException('Give a Bangladeshi mobile number, e.g. 01712345678.');
        }
        if ($field === 'work_email' && ! filter_var($value, FILTER_VALIDATE_EMAIL)) {
            throw new BizException('That is not an email address.');
        }
        if ($field === 'blood_group' && ! in_array(strtoupper($value), UserProfile::BLOOD, true)) {
            throw new BizException('Blood group must be one of '.implode(', ', UserProfile::BLOOD).'.');
        }

        return $field === 'blood_group' ? strtoupper($value) : $value;
    }

    public static function create(User $u, array $data): ProfileChangeRequest
    {
        $req = ProfileChangeRequest::create(['user_id' => $u->id, 'status' => 'PENDING'] + $data);
        Audit::log('profile.request', $req, null, ['kind' => $req->kind, 'field' => $req->field]);
        Notifier::send(Notifier::usersWithPerm('cards.manage'), 'Profile change request', $u->name.': '.($req->kind === 'REPRINT' ? 'card reprint' : (ProfileChangeRequest::FIELDS[$req->field] ?? $req->field)), 'info', '/cards/requests');

        return $req;
    }

    public static function decide(ProfileChangeRequest $req, bool $approve, User $by, ?string $note = null): void
    {
        DB::transaction(function () use ($req, $approve, $by, $note) {
            $req = ProfileChangeRequest::lockForUpdate()->findOrFail($req->id);
            if ($req->status !== 'PENDING') {
                throw new BizException('This request was already answered.');
            }
            if ($approve) {
                static::apply($req, $by);
            }
            $req->update(['status' => $approve ? 'APPROVED' : 'REJECTED', 'note' => $note ? Str::limit($note, 290, '') : null, 'decided_by' => $by->id, 'decided_at' => now()]);
            Audit::log($approve ? 'profile.approve' : 'profile.reject', $req);
            Notifier::send($req->user_id, $approve ? 'Your request was approved' : 'Your request was not approved', $note ?: null);
        });
    }

    private static function apply(ProfileChangeRequest $req, User $by): void
    {
        $u = $req->user;
        if ($req->kind === 'REPRINT') {
            CardService::issue($u, $req->card?->type ?? 'STAFF_ID', $by);

            return;
        }
        $profile = UserProfile::of($u);
        match ($req->field) {
            'name', 'name_bn' => $u->update([$req->field => $req->value]),
            'title' => $u->update(['position' => $req->value]),
            'portrait' => $profile->update(['portrait' => $req->file]),
            default => $profile->update([$req->field => $req->value]),
        };
    }
}
