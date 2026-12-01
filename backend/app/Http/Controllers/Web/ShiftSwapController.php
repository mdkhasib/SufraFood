<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Roster;
use App\Models\ShiftSwap;
use App\Models\User;
use App\Services\ShiftSwapService;
use Illuminate\Http\Request;

/** Shift swap requests: mine, asked of me, and (branch manager) to approve. */
class ShiftSwapController extends Controller
{
    public function index(Request $r)
    {
        $u = $r->user();
        $all = ShiftSwap::with('requester', 'target', 'decider')->latest('id')->limit(200)->get();
        $toDecide = $all->filter(fn ($s) => $s->status === 'PENDING_MANAGER' && ShiftSwapService::canDecide($s, $u))->values();
        $mine = $all->filter(fn ($s) => in_array($u->id, [$s->requester_id, $s->target_id]))->values();
        $myRoster = Roster::with('shift')->where('user_id', $u->id)->whereBetween('date', [today(), today()->addDays(21)])->orderBy('date')->get();
        $colleagues = User::where('status', 'ACTIVE')->where('location_id', $u->location_id)->where('id', '!=', $u->id)->orderBy('name')->get();
        $theirs = Roster::with('shift')->whereIn('user_id', $colleagues->pluck('id'))->whereBetween('date', [today(), today()->addDays(21)])->get()
            ->groupBy(fn ($x) => $x->date->toDateString())->map(fn ($g) => $g->mapWithKeys(fn ($x) => [$x->user_id => ShiftSwapService::label($x)]));
        $recent = $toDecide->isEmpty() && ($u->hasPerm('shifts.manage') || $u->is_super_admin)
            ? $all->filter(fn ($s) => $s->status !== 'PENDING_MANAGER' && $s->requester?->location_id === $u->location_id)->take(20)->values() : collect();

        return view('attendance.swaps', compact('toDecide', 'mine', 'myRoster', 'colleagues', 'theirs', 'recent'));
    }

    public function store(Request $r)
    {
        $r->validate(['target_id' => 'required|exists:users,id', 'date' => 'required|date']);
        ShiftSwapService::request($r->user(), User::findOrFail($r->target_id), $r->date, $r->input('reason'));

        return back()->with('ok', 'Asked — your colleague has to agree, then the manager approves');
    }

    public function act(Request $r, ShiftSwap $swap, string $action)
    {
        match ($action) {
            'accept' => ShiftSwapService::respond($swap, $r->user(), true),
            'decline' => ShiftSwapService::respond($swap, $r->user(), false),
            'approve' => ShiftSwapService::decide($swap, $r->user(), true, $r->input('note')),
            'reject' => ShiftSwapService::decide($swap, $r->user(), false, $r->input('note')),
            'cancel' => ShiftSwapService::cancel($swap, $r->user()),
        };

        return back()->with('ok', ['accept' => 'You agreed — the manager approves next', 'decline' => 'Declined', 'approve' => 'Approved — the rosters are switched', 'reject' => 'Rejected', 'cancel' => 'Cancelled'][$action]);
    }
}
