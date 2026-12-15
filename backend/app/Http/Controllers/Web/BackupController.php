<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\BackupSale;
use App\Models\BackupSource;
use App\Models\PosOrder;
use App\Services\PosService;
use App\Services\SalesBackup;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Sales backup: the icon on the POS (main server) and the list of received bills (backup server). */
class BackupController extends Controller
{
    /** the last 5 finished bills under the POS, and how many still wait for the backup server */
    public function recent(Request $r): array
    {
        $u = $r->user();
        $loc = PosService::currentShift($u)?->location_id ?? $u->location_id;
        $on = SalesBackup::on();

        return ['backup' => $on, 'waiting' => $on ? SalesBackup::waiting($u) : 0,
            'sales' => PosOrder::with('table')->whereIn('status', SalesBackup::FINAL)->where('location_id', $loc)
                ->orderByRaw('coalesce(paid_at, created_at) desc')->orderByDesc('id')->limit(5)->get()
                ->map(fn ($o) => ['id' => $o->id, 'number' => $o->number, 'status' => $o->status, 'type' => $o->table?->name ?? str_replace('_', ' ', $o->order_type),
                    'total' => (float) $o->total, 'at' => ($o->paid_at ?? $o->created_at)->format('h:i A'), 'sent' => $o->backed_up_at !== null,
                    'receipt' => $o->status === 'PAID' ? route('pos.receipt', $o) : null])];
    }

    /** sends every waiting bill, or only the ticked ones */
    public function send(Request $r): array
    {
        $r->validate(['ids' => 'nullable|array|max:100', 'ids.*' => 'integer']);

        return SalesBackup::send($r->user(), ids: $r->has('ids') ? array_map('intval', (array) $r->input('ids')) : null);
    }

    // ---------- backup server ----------

    private function query(Request $r): Builder
    {
        abort_unless(SalesBackup::canView($r->user()), 403);
        $r->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        return BackupSale::query()
            ->when($r->filled('from'), fn ($q) => $q->where('sold_at', '>=', Carbon::parse($r->from)->startOfDay()))
            ->when($r->filled('to'), fn ($q) => $q->where('sold_at', '<=', Carbon::parse($r->to)->endOfDay()))
            ->when($r->filled('branch'), fn ($q) => $q->where('branch', $r->branch))
            ->when($r->filled('q'), fn ($q) => $q->where('number', 'like', '%'.$r->q.'%'));
    }

    public function index(Request $r): View
    {
        $q = $this->query($r);

        return view('backup.index', [
            'sources' => BackupSource::withCount('sales')->withSum(['sales as kept_total' => fn ($w) => $w->where('status', 'PAID')], 'total')->latest('last_at')->get(),
            'branches' => BackupSale::whereNotNull('branch')->distinct()->orderBy('branch')->pluck('branch'),
            'paid' => (clone $q)->where('status', 'PAID')->count(), 'total' => (float) (clone $q)->where('status', 'PAID')->sum('total'),
            'sales' => $q->latest('sold_at')->latest('id')->paginate(40)->withQueryString(),
        ]);
    }

    public function show(Request $r, BackupSale $sale): View
    {
        abort_unless(SalesBackup::canView($r->user()), 403);

        return view('backup.show', ['s' => $sale]);
    }

    /** every bill of the chosen days as a spreadsheet file */
    public function csv(Request $r): StreamedResponse
    {
        $q = $this->query($r);
        // a cell starting with = + - @ would run as a formula in Excel
        $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'".$v : $v;

        return response()->streamDownload(function () use ($q, $safe) {
            $f = fopen('php://output', 'w');
            fwrite($f, "\xEF\xBB\xBF");
            fputcsv($f, ['Bill', 'Status', 'Time', 'Branch', 'Cashier', 'Type', 'Items', 'Subtotal', 'Discount', 'Service', 'VAT', 'Total', 'Paid by'], escape: '');
            foreach ($q->lazyById(500) as $s) {
                $d = $s->data;
                fputcsv($f, array_map($safe, [$s->number, $s->status, $s->sold_at?->format('Y-m-d H:i'), $s->branch, $s->cashier, $s->order_type,
                    collect($d['lines'] ?? [])->map(fn ($l) => ($l['name'] ?? $l['code'] ?? '?').' x'.($l['qty'] ?? 0))->join(', '),
                    $d['subtotal'] ?? 0, $s->discount, $d['service_charge'] ?? 0, $s->vat, $s->total,
                    collect($d['payments'] ?? [])->map(fn ($p) => ($p['method'] ?? '').' '.($p['amount'] ?? 0))->join(', ')]), escape: '');
            }
            fclose($f);
        }, 'sales-backup-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
