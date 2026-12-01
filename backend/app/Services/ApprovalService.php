<?php

namespace App\Services;

use App\Exceptions\BizException;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\AttendanceCorrection;
use App\Models\Delegation;
use App\Models\LeaveRequest;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\PayrollRun;
use App\Models\ReimbursementClaim;
use App\Models\Requisition;
use App\Models\SalaryAdvance;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Approval flows (Company settings → Approval flows). A flow is chosen by request type (and, when set,
 * the request's category), branch and amount. Each step is
 *   APPROVE – someone approves / rejects, optionally only above an amount, or
 *   ADVANCE – accounts pays an advance (e.g. the repair shop wants money first); skipped when none was asked for.
 * After the work is done a flow can name who finally closes it (the requester, a role, a person, the branch head…).
 */
class ApprovalService
{
    public const TYPES = [
        'FOOD_ORDER', 'RAW_MATERIAL', 'SUPPLIES', 'EQUIPMENT', 'REPAIR', 'PURCHASE', 'TRANSFER',
        'LEAVE', 'ATTENDANCE_CORRECTION', 'REIMBURSEMENT', 'SALARY_ADVANCE', 'PAYROLL',
    ];

    public const TYPE_LABELS = [
        'FOOD_ORDER' => 'Food order (branch → kitchen)', 'RAW_MATERIAL' => 'Raw material', 'SUPPLIES' => 'Supplies', 'EQUIPMENT' => 'Equipment',
        'REPAIR' => 'Repair / maintenance', 'PURCHASE' => 'Purchase', 'TRANSFER' => 'Branch transfer', 'LEAVE' => 'Leave',
        'ATTENDANCE_CORRECTION' => 'Attendance correction', 'REIMBURSEMENT' => 'Refund claim', 'SALARY_ADVANCE' => 'Salary advance', 'PAYROLL' => 'Payroll run',
    ];

    /** Who a step (or the closing) goes to. */
    public const BY = ['role' => 'Anyone with role', 'user' => 'A specific person', 'direct_manager' => "Requester's manager", 'location_manager' => 'Head of the branch / location'];

    public const CLOSE_BY = ['' => 'Nobody — closes by itself when done', 'requester' => 'The requester', 'fulfiller' => 'The department that did the work', 'location_manager' => 'Head of the branch / location', 'role' => 'Anyone with role', 'user' => 'A specific person'];

    public static function typeOf(Model $m): string
    {
        return match (true) {
            $m instanceof Requisition => $m->type,
            $m instanceof LeaveRequest => 'LEAVE',
            $m instanceof AttendanceCorrection => 'ATTENDANCE_CORRECTION',
            $m instanceof ReimbursementClaim => 'REIMBURSEMENT',
            $m instanceof SalaryAdvance => 'SALARY_ADVANCE',
            $m instanceof PayrollRun => 'PAYROLL',
            default => 'OTHER',
        };
    }

    public static function amountOf(Model $m): float
    {
        return (float) match (true) {
            $m instanceof Requisition => $m->estimated_amount,
            $m instanceof ReimbursementClaim, $m instanceof SalaryAdvance => $m->amount,
            $m instanceof PayrollRun => $m->total_net,
            default => 0,
        };
    }

    public static function titleOf(Model $m): string
    {
        return match (true) {
            $m instanceof Requisition => ($m->category?->name ?? $m->typeLabel()).' '.$m->number.' · '.$m->fromLocation?->name,
            $m instanceof LeaveRequest => 'Leave: '.$m->user?->name.' ('.$m->from_date->format('d M').' – '.$m->to_date->format('d M').')',
            $m instanceof AttendanceCorrection => 'Attendance correction: '.$m->user?->name.' '.$m->date->format('d M'),
            $m instanceof ReimbursementClaim => 'Refund claim: '.$m->user?->name.' ৳'.number_format($m->amount),
            $m instanceof SalaryAdvance => 'Salary advance: '.$m->user?->name.' ৳'.number_format($m->amount),
            $m instanceof PayrollRun => 'Payroll run '.$m->month.' ৳'.number_format($m->total_net),
            default => class_basename($m),
        };
    }

    public static function locationOf(Model $m): ?int
    {
        return match (true) {
            $m instanceof Requisition => $m->from_location_id,
            $m instanceof PayrollRun => null,
            default => $m->user?->location_id,
        };
    }

    /** The flow for a request: its category's own flow first, then the request type's; branch-specific before "all". */
    public static function ruleFor(Model $m): ?ApprovalRule
    {
        $type = static::typeOf($m);
        $amount = static::amountOf($m);
        $loc = static::locationOf($m);
        $cat = $m instanceof Requisition ? $m->category_id : null;

        return ApprovalRule::where('request_type', $type)->where('active', true)
            ->where(fn ($q) => $q->whereNull('category_id')->when($cat, fn ($w) => $w->orWhere('category_id', $cat)))
            ->where(fn ($q) => $q->whereNull('location_id')->orWhere('location_id', $loc))
            ->where('min_amount', '<=', $amount)
            ->where(fn ($q) => $q->whereNull('max_amount')->orWhere('max_amount', '>=', $amount))
            ->orderByRaw('category_id is null')
            ->orderByRaw('location_id is null')
            ->orderByDesc('min_amount')
            ->first();
    }

    /** Start the approval chain. Returns true when auto-approved immediately. */
    public static function start(Model $m, User $requester): bool
    {
        $amount = static::amountOf($m);
        $loc = static::locationOf($m);
        $rule = static::ruleFor($m);
        if ($m instanceof Requisition) {
            $m->update(['close_by' => $rule?->close_by ?: null, 'close_value' => $rule?->close_value]);
        }

        $levels = $rule?->levels ?? [];
        $level = 0;
        $firstPending = null;
        foreach ($levels as $lv) {
            $level++;
            $by = $lv['by'] ?? 'role';
            $value = $lv['value'] ?? null;
            $kind = ($lv['kind'] ?? 'APPROVE') === 'ADVANCE' ? 'ADVANCE' : 'APPROVE';
            $userId = static::resolveUser($by, $value, $requester, $loc);
            $skip = match ($kind) {
                // an advance step only when the requester asked for one
                'ADVANCE' => ! ($m instanceof Requisition && (float) $m->advance_amount > 0),
                default => ($userId && $userId === $requester->id)
                    || ($by === 'role' && $requester->role?->key === $value)
                    || (in_array($by, ['direct_manager', 'location_manager']) && ! $userId)
                    || ((float) ($lv['min_amount'] ?? 0) > 0 && $amount < (float) $lv['min_amount']),
            };
            $step = ApprovalStep::create([
                'approvable_type' => $m->getMorphClass(), 'approvable_id' => $m->getKey(),
                'level' => $level, 'kind' => $kind, 'label' => $lv['label'] ?? null, 'approver_by' => $by, 'approver_value' => $value,
                'approver_user_id' => $userId, 'status' => $skip ? 'SKIPPED' : 'WAITING',
            ]);
            if (! $skip && ! $firstPending) {
                $firstPending = $step;
            }
        }
        if (! $firstPending) {
            static::finalize($m, true, $requester, null);

            return true;
        }
        static::activate($firstPending, $rule?->sla_minutes);

        return false;
    }

    public static function resolveUser(string $by, $value, ?User $requester, ?int $loc): ?int
    {
        return match ($by) {
            'user' => (int) $value ?: null,
            'direct_manager' => $requester?->manager_id,
            'location_manager' => $loc ? Location::find($loc)?->manager_id : null,
            default => null,
        };
    }

    protected static function activate(ApprovalStep $step, ?int $sla = null): void
    {
        $step->update(['status' => 'PENDING', 'due_at' => $sla ? now()->addMinutes($sla) : null]);
        $m = $step->approvable;
        if ($step->kind === 'ADVANCE') {
            Notifier::send(static::approversFor($step), '💸 Advance to pay', static::titleOf($m).' · ৳'.number_format((float) $m->advance_amount).($m->advance_note ? ' · '.$m->advance_note : ''), 'approval', '/approvals');

            return;
        }
        Notifier::send(static::approversFor($step), 'Approval needed', static::titleOf($m), 'approval', '/approvals');
    }

    /** Users who may act on a pending step. */
    public static function approversFor(ApprovalStep $step): Collection
    {
        if ($step->approver_user_id) {
            $ids = [$step->approver_user_id];
            $ids = array_merge($ids, Delegation::where('from_user_id', $step->approver_user_id)
                ->whereDate('from_date', '<=', today())->whereDate('to_date', '>=', today())->pluck('to_user_id')->all());

            return User::whereIn('id', $ids)->get();
        }
        if ($step->approver_by === 'role') {
            $users = User::whereHas('role', fn ($q) => $q->where('key', $step->approver_value))->where('status', 'ACTIVE')->get();
            $delegates = Delegation::whereIn('from_user_id', $users->pluck('id'))
                ->whereDate('from_date', '<=', today())->whereDate('to_date', '>=', today())->pluck('to_user_id');

            return $users->merge(User::whereIn('id', $delegates)->get());
        }

        return collect();
    }

    public static function canAct(ApprovalStep $step, User $user): bool
    {
        if ($step->status !== 'PENDING') {
            return false;
        }
        if ($user->is_super_admin) {
            return true;
        }

        // whoever the flow names (a person, the direct/location manager, or a role holder) may act
        return static::approversFor($step)->contains('id', $user->id);
    }

    /** Pending steps the user can act on. */
    public static function inbox(User $user): Collection
    {
        return ApprovalStep::where('status', 'PENDING')->with('approvable')->orderBy('created_at')->get()
            ->filter(fn ($s) => $s->approvable && static::canAct($s, $user))->values();
    }

    /**
     * Approve / reject a step. For an ADVANCE step "approve" = the advance was paid ($pay: money_account_id,
     * amount, reference) and "reject" = no advance after all (the flow goes on).
     */
    public static function act(ApprovalStep $step, User $user, bool $approve, ?string $comment = null, array $pay = []): void
    {
        if (! static::canAct($step, $user)) {
            throw new BizException('You cannot act on this approval.');
        }
        $m = $step->approvable;
        if ($step->kind === 'ADVANCE') {
            static::actAdvance($step, $user, $approve, $comment, $pay);

            return;
        }
        $amount = static::amountOf($m);
        if ($approve && $user->approval_limit !== null && ! $user->is_super_admin && $amount > $user->approval_limit) {
            throw new BizException('Amount ৳'.number_format($amount).' is above your approval limit of ৳'.number_format($user->approval_limit).'.');
        }
        if (! $approve && ! $comment) {
            throw new BizException('Please give a reason for rejecting.');
        }
        DB::transaction(function () use ($step, $user, $approve, $comment, $m) {
            $onBehalf = ($step->approver_user_id && $step->approver_user_id !== $user->id) ? $step->approver_user_id : null;
            $step->update(['status' => $approve ? 'APPROVED' : 'REJECTED', 'acted_by' => $user->id, 'acted_at' => now(), 'comment' => $comment, 'on_behalf_of' => $onBehalf]);
            Audit::log($approve ? 'approval.approved' : 'approval.rejected', $m, null, ['level' => $step->level, 'comment' => $comment]);
            if (! $approve) {
                ApprovalStep::where('approvable_type', $step->approvable_type)->where('approvable_id', $step->approvable_id)
                    ->where('status', 'WAITING')->update(['status' => 'SKIPPED']);
                static::finalize($m, false, $user, $comment);

                return;
            }
            static::next($step, $m, $user, $comment);
        });
    }

    protected static function next(ApprovalStep $step, Model $m, User $user, ?string $comment): void
    {
        $next = ApprovalStep::where('approvable_type', $step->approvable_type)->where('approvable_id', $step->approvable_id)
            ->where('status', 'WAITING')->orderBy('level')->first();
        if ($next) {
            static::activate($next);
        } else {
            static::finalize($m, true, $user, $comment);
        }
    }

    /** Accounts pays (or declines) the advance the requester asked for. */
    protected static function actAdvance(ApprovalStep $step, User $user, bool $paid, ?string $comment, array $pay): void
    {
        $m = $step->approvable;
        if (! $m instanceof Requisition) {
            throw new BizException('Advance steps are for requests only.');
        }
        DB::transaction(function () use ($step, $user, $paid, $comment, $pay, $m) {
            if ($paid) {
                $amount = round((float) ($pay['amount'] ?? $m->advance_amount), 2);
                $ma = MoneyAccount::find($pay['money_account_id'] ?? 0);
                if ($amount <= 0 || ! $ma) {
                    throw new BizException('Choose the cash / bank / bKash account the advance is paid from, and the amount.');
                }
                LedgerService::ensureFunds($ma, $amount);
                $m->update(['advance_paid' => $amount, 'advance_paid_at' => now(), 'advance_paid_by' => $user->id, 'advance_money_account_id' => $ma->id, 'advance_ref' => $pay['reference'] ?? null]);
                LedgerService::post('Advance for '.$m->number.($m->advance_note ? ' · '.$m->advance_note : ''), [
                    ['code' => '1310', 'debit' => $amount, 'location_id' => $m->from_location_id],
                    LedgerService::moneyLine($ma, 0, $amount, $m->number),
                ], $m, $m->from_location_id);
                RequisitionService::note($m, $user, 'Advance ৳'.number_format($amount).' paid from '.$ma->name.(! empty($pay['reference']) ? ' (ref '.$pay['reference'].')' : ''));
                Notifier::send($m->requester_id, '💸 Advance paid · '.$m->number, '৳'.number_format($amount).' from '.$ma->name, 'success', '/requisitions/'.$m->id);
            } else {
                RequisitionService::note($m, $user, 'No advance paid'.($comment ? ': '.$comment : ''));
            }
            $step->update(['status' => $paid ? 'APPROVED' : 'SKIPPED', 'acted_by' => $user->id, 'acted_at' => now(), 'comment' => $comment ?: ($paid ? 'Advance paid' : 'No advance')]);
            Audit::log($paid ? 'approval.advance_paid' : 'approval.advance_skipped', $m, null, ['level' => $step->level]);
            static::next($step, $m, $user, $comment);
        });
    }

    public static function finalize(Model $m, bool $approved, User $by, ?string $comment): void
    {
        match (true) {
            $m instanceof Requisition => $approved ? RequisitionService::onApproved($m, $by) : RequisitionService::onRejected($m, $by, $comment),
            $m instanceof AttendanceCorrection => AttendanceService::onCorrectionDecided($m, $approved, $by),
            $m instanceof LeaveRequest => static::simple($m, $approved, 'Leave request'),
            $m instanceof ReimbursementClaim => static::simple($m, $approved, 'Refund claim'),
            $m instanceof SalaryAdvance => static::simple($m, $approved, 'Salary advance'),
            $m instanceof PayrollRun => $m->update(['status' => $approved ? 'APPROVED' : 'DRAFT']),
            default => null,
        };
    }

    protected static function simple(Model $m, bool $approved, string $label): void
    {
        $m->update(['status' => $approved ? 'APPROVED' : 'REJECTED']);
        if ($m->user_id) {
            Notifier::send($m->user_id, $label.' '.($approved ? 'approved' : 'rejected'), static::titleOf($m), $approved ? 'success' : 'warning');
        }
    }

    /** Timeline of steps for display. */
    public static function stepsFor(Model $m): Collection
    {
        return ApprovalStep::where('approvable_type', $m->getMorphClass())->where('approvable_id', $m->getKey())
            ->with('actor')->orderBy('level')->get();
    }

    /** Human label of a step / closer ("Accounts Manager", "Tanjila Ahmed", "Requester's manager"…). */
    public static function whoLabel(?string $by, $value, ?array $roles = null, ?array $users = null): string
    {
        return match ($by) {
            'role' => ($roles ?? \App\Models\Role::pluck('name', 'key')->all())[$value] ?? (string) $value,
            'user' => ($users ?? [])[$value] ?? (User::find($value)?->name ?? '?'),
            'requester' => 'The requester',
            'fulfiller' => 'The department that did the work',
            null, '' => '—',
            default => static::BY[$by] ?? $by,
        };
    }
}
