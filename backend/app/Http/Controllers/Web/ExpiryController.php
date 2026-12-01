<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Item;
use App\Models\Location;
use App\Models\StockBatch;
use App\Services\ExpiryService;
use Illuminate\Http\Request;

/** Expiry & labels: batches by location with days left, new labels, printing. */
class ExpiryController extends Controller
{
    protected function locations(Request $r)
    {
        $u = $r->user();

        return $u->isGroupWide() ? Location::where('active', true)->orderBy('name')->get() : Location::whereKey($u->location_id)->get();
    }

    public function index(Request $r)
    {
        $locs = $this->locations($r);
        $loc = $r->integer('location') ?: ($r->user()->location_id ?? $locs->first()?->id);
        abort_unless($locs->contains('id', $loc), 403);
        $show = $r->input('show', 'active');
        $batches = StockBatch::with('item', 'creator')->where('location_id', $loc)
            ->when($show === 'active', fn ($q) => $q->where('status', 'ACTIVE'))->orderByRaw('status = "ACTIVE" desc')->orderBy('expires_at')->limit(300)->get();
        $items = Item::where('active', true)->where('has_expiry', true)->orderBy('name')->get(['id', 'code', 'name', 'name_bn', 'unit', 'shelf_life_hours']);

        return view('inv.expiry', compact('locs', 'loc', 'batches', 'items', 'show'));
    }

    /** New batch from the label form, then open its labels. */
    public function store(Request $r)
    {
        $r->validate(['item_id' => 'required|exists:items,id', 'location_id' => 'required', 'qty' => 'nullable|numeric|min:0', 'produced_at' => 'required|date', 'labels' => 'required|integer|min:1|max:200']);
        abort_unless($this->locations($r)->contains('id', (int) $r->location_id), 403);
        $b = ExpiryService::batch((int) $r->location_id, Item::findOrFail($r->item_id), (float) ($r->qty ?? 0), $r->produced_at, 'LABEL', null, $r->input('expires_at') ?: null);

        return redirect()->route('expiry.labels', ['batch' => $b, 'n' => $r->integer('labels')]);
    }

    public function labels(Request $r, StockBatch $batch)
    {
        abort_unless($this->locations($r)->contains('id', $batch->location_id), 403);

        return view('inv.labels', ['b' => $batch->load('item', 'location'), 'n' => max(1, min(200, $r->integer('n', 1))), 'size' => \App\Support\Features::setting('expiry.label_size', '50x30')]);
    }

    public function close(Request $r, StockBatch $batch, string $how)
    {
        abort_unless($this->locations($r)->contains('id', $batch->location_id), 403);
        ExpiryService::close($batch, $r->user(), $how === 'discard' ? 'DISCARDED' : 'FINISHED', $r->filled('qty') ? (float) $r->qty : null);

        return back()->with('ok', $how === 'discard' ? 'Batch thrown away (booked as wastage)' : 'Batch marked as used up');
    }
}
