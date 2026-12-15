<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\SalesBackup;
use App\Services\SalesReport;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** POS → Branch sales report: by month or between two dates, per branch and per day, cash / card / bKash … and the total. */
class SalesReportController extends Controller
{
    public function index(Request $r): View
    {
        $r->validate(['month' => 'nullable|date_format:Y-m', 'from' => 'nullable|date', 'to' => 'nullable|date', 'branch' => 'nullable|string|max:120', 'source' => 'nullable|in:own,backup']);
        // a backup server reports the bills it received; it can still show its own POS bills
        $isBackup = SalesBackup::mode() === 'BACKUP';
        $source = $isBackup ? ($r->input('source') ?: 'backup') : 'own';

        if ($r->filled('from') || $r->filled('to')) {
            $from = Carbon::parse($r->input('from', $r->input('to')))->startOfDay();
            $to = Carbon::parse($r->input('to', $r->input('from')))->endOfDay();
            if ($to->lt($from)) {
                [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
            }
            $month = null;
        } else {
            $month = $r->input('month', now()->format('Y-m'));
            $from = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfMonth();
            $to = $from->copy()->endOfMonth();
        }

        return view('pos.sales-report', [
            'report' => SalesReport::build($r->user(), $from, $to, $source, $r->input('branch')),
            'branches' => SalesReport::branches($r->user(), $source),
            'from' => $from, 'to' => $to, 'month' => $month, 'source' => $source, 'isBackup' => $isBackup,
        ]);
    }
}
