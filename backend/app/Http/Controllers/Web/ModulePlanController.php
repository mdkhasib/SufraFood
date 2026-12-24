<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\MoneyAccount;
use App\Services\LedgerService;
use App\Services\ModulePlan;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Super Admin → Start-up plan: start the software one part at a time. */
class ModulePlanController extends Controller
{
    public function index(): View
    {
        $stages = collect(ModulePlan::stages())->map(fn ($s, $k) => $s + [
            'key' => $k, 'running' => ModulePlan::started($k), 'since' => ModulePlan::startedOn($k), 'checks' => ModulePlan::checks($k),
            'blocked' => collect($s['needs'])->reject(fn ($n) => ModulePlan::started($n))->map(fn ($n) => ModulePlan::stages()[$n]['name'])->values()->all(),
        ]);

        return view('super.plan', [
            'stages' => $stages,
            'accounting' => LedgerService::enabled(),
            'moneyAccounts' => MoneyAccount::with('location')->where('active', true)->orderBy('location_id')->orderBy('name')->get(),
            'stockValue' => ModulePlan::stockValue(),
            'opening' => ModulePlan::openingEntry(),
        ]);
    }

    public function start(Request $r, string $stage): RedirectResponse
    {
        abort_unless(isset(ModulePlan::stages()[$stage]), 404);
        ModulePlan::start($stage, $r->user());

        return back()->with('ok', __(ModulePlan::stages()[$stage]['name']).' — '.__('started'));
    }

    public function stop(Request $r, string $stage): RedirectResponse
    {
        abort_unless(isset(ModulePlan::stages()[$stage]), 404);
        ModulePlan::stop($stage, $r->user());

        return back()->with('ok', __(ModulePlan::stages()[$stage]['name']).' — '.__('paused. Its data is kept.'));
    }

    public function opening(Request $r): RedirectResponse
    {
        $r->validate(['date' => 'required|date', 'amounts' => 'array', 'amounts.*' => 'nullable|numeric|min:0', 'stock' => 'nullable|boolean']);
        $e = ModulePlan::postOpening((array) $r->input('amounts', []), $r->boolean('stock') ? ModulePlan::stockValue() : 0, $r->input('date'), $r->user());

        return back()->with('ok', __('Opening balances posted').' ('.$e->number.')');
    }
}
