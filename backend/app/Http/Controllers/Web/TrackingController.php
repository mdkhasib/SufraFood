<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Models\User;
use App\Services\Audit;
use App\Services\TrackingService;
use Illuminate\Http\Request;

/** Live map of a branch: its zone, who is on duty, where they were last seen, and one person's trail today. */
class TrackingController extends Controller
{
    private function branches(Request $r)
    {
        $u = $r->user();

        return Location::where('type', 'BRANCH')->where('active', true)->when(! $u->isGroupWide(), fn ($q) => $q->where('id', $u->location_id))->orderBy('name')->get();
    }

    public function index(Request $r)
    {
        $branches = $this->branches($r);
        $loc = $branches->firstWhere('id', $r->integer('location')) ?? $branches->first();
        abort_unless($loc, 404, 'No branch to show.');
        $u = $r->user();

        return view('attendance.tracking', ['branches' => $branches, 'loc' => $loc, 'board' => TrackingService::board($loc), 'on' => TrackingService::on(),
            'focus' => $r->integer('user') ?: null, 'canEdit' => $u->is_super_admin || $u->is_company_admin || ($u->hasPerm('attendance.manage') && $u->isGroupWide())]);
    }

    /** JSON for the map refresh */
    public function feed(Request $r)
    {
        $loc = $this->branches($r)->firstWhere('id', $r->integer('location')) ?? abort(404);
        $out = ['board' => TrackingService::board($loc)];
        if ($r->filled('user')) {
            $p = User::findOrFail($r->integer('user'));
            abort_unless($r->user()->isGroupWide() || (int) $p->location_id === (int) $loc->id, 403);
            $out['trail'] = TrackingService::trail($p);
        }

        return $out;
    }

    /** branch zone: centre (click on the map), radius for everyone, radius for floor staff, minutes */
    public function zone(Request $r, Location $location)
    {
        $u = $r->user();
        abort_unless($u->is_super_admin || $u->is_company_admin || ($u->hasPerm('attendance.manage') && $u->isGroupWide()), 403);
        $d = $r->validate(['lat' => 'required|numeric|between:-90,90', 'lng' => 'required|numeric|between:-180,180', 'radius_m' => 'required|integer|min:20|max:2000',
            'floor_radius_m' => 'required|integer|min:10|max:2000', 'away_minutes' => 'required|integer|min:1|max:240']);
        $before = $location->only(array_keys($d));
        $location->update($d);
        Audit::log('tracking.zone', $location, $before, $d);

        return back()->with('ok', $location->name.': zone saved.');
    }
}
