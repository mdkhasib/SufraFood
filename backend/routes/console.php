<?php

use App\Models\ApprovalStep;
use App\Services\ApprovalService;
use App\Services\AttendanceService;
use App\Services\ExpiryService;
use App\Services\Notifier;
use App\Services\RequisitionService;
use App\Services\TaskService;
use App\Support\Features;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| One heartbeat that runs every minute: recurring tasks, overdue escalation,
| no-show alerts, auto check-out, fixed orders, approval SLA escalation.
*/
/** the checks of one database (production, and the demo database while demo mode is on) */
$opsTick = function (): array
{
    Features::flush();
    $out = [
        'recurring_tasks' => TaskService::generateRecurring(),
        'escalated_tasks' => TaskService::escalateOverdue(),
        'task_reminders' => TaskService::sendReminders(),
        'no_show_alerts' => AttendanceService::noShowCheck(),
        'auto_checkouts' => AttendanceService::autoClose(),
        'standing_created' => RequisitionService::generateStanding(),
        'standing_submitted' => RequisitionService::submitDueStanding(),
        'expiry_alerts' => ExpiryService::alerts(),
    ];
    $sla = 0;
    foreach (ApprovalStep::where('status', 'PENDING')->whereNotNull('due_at')->where('due_at', '<', now())->get() as $step) {
        $approvers = ApprovalService::approversFor($step);
        $managers = $approvers->pluck('manager_id')->filter()->unique()->all();
        Notifier::send($managers ?: $approvers, 'Approval overdue', ApprovalService::titleOf($step->approvable), 'warning', '/approvals');
        $step->update(['due_at' => null]);
        $sla++;
    }
    $out['approval_escalations'] = $sla;
    // fixed assets: last month's depreciation on the 1st (once)
    $last = now()->subMonth()->format('Y-m');
    if (now()->day === 1 && (int) Features::setting('assets.auto_depreciate', 1) && Features::setting('assets.auto_done') !== $last && \App\Models\Asset::exists()) {
        $out['depreciation'] = \App\Services\AssetService::runUpTo($last)['amount'];
        Features::setSetting('assets.auto_done', $last);
    }

    return $out;
};

Artisan::command('ops:tick', function () use ($opsTick) {
    \App\Support\DemoDb::use(false);
    $out = $opsTick();
    if (\App\Support\DemoDb::modeOn()) {
        \App\Support\DemoDb::use(true);
        try {
            $out['demo'] = $opsTick();
        } finally {
            \App\Support\DemoDb::use(false);
        }
    }
    $this->line(json_encode($out));
})->purpose('Run GroupOps scheduled checks');

Schedule::command('ops:tick')->everyMinute()->withoutOverlapping();
