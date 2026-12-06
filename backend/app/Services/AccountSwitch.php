<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The Super Admin can "switch" into any other active account to test what that person sees
 * (web: the session remembers who switched; app: a separate token named "switch:<admin id>").
 * Every switch is written to the audit log.
 */
class AccountSwitch
{
    public const TOKEN_PREFIX = 'switch:';

    /** the accounts worth testing first, by employee ID */
    public const KEY = [
        'E-1001' => 'MD / Owner', 'E-1002' => 'GM / Company Admin', 'E-1020' => 'HR Manager', 'E-1010' => 'Accounts Manager',
        'E-1030' => 'Purchase Manager', 'E-1031' => 'Buyer', 'E-1040' => 'Warehouse Mgr', 'E-1050' => 'CK Head Chef',
        'E-1060' => 'Driver', 'E-1070' => 'Catering Mgr', 'E-2001' => 'Branch Mgr Gulshan', 'E-2004' => 'Team Lead (proxy)',
        'E-2008' => 'Worker', 'E-2011' => 'Cashier (POS)',
    ];

    /** $demo: the target is in the demo database (ids there do not match production ids) */
    public static function allowed(?User $admin, User $target, bool $demo = false): bool
    {
        return $admin && $admin->is_super_admin && ($demo || $admin->id !== $target->id) && ! $target->is_super_admin && $target->status === 'ACTIVE';
    }

    /** key accounts first, then everybody else (search by name, ID, mobile, role or branch) */
    public static function accounts(string $q = '', int $limit = 300, ?string $role = null): Collection
    {
        $q = trim($q);
        $list = User::with('role', 'location')->where('status', 'ACTIVE')->where('is_super_admin', false)
            ->when($role === 'MEMBER', fn ($w) => $w->where('account_type', 'MEMBER'), fn ($w) => $w->when($role, fn ($x) => $x->whereHas('role', fn ($y) => $y->where('key', $role))))
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('employee_code', 'like', "%$q%")->orWhere('phone', 'like', "%$q%")
                ->orWhereHas('role', fn ($x) => $x->where('name', 'like', "%$q%"))->orWhereHas('location', fn ($x) => $x->where('name', 'like', "%$q%"))))
            ->orderBy('location_id')->orderBy('employee_code')->limit($limit)->get();
        $order = array_flip(array_keys(self::KEY));

        return $list->sortBy(fn ($u) => [isset($order[$u->employee_code]) ? 0 : 1, $order[$u->employee_code] ?? 0, $u->location_id ?? 0, $u->employee_code])->values();
    }

    public static function row(User $u): array
    {
        return [
            'id' => $u->id, 'employee_code' => $u->employee_code, 'name' => $u->name, 'phone' => $u->phone,
            'role' => $u->role?->name, 'location' => $u->location?->name, 'key' => self::KEY[$u->employee_code] ?? null,
        ];
    }
}
