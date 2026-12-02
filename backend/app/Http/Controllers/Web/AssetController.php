<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Item;
use App\Models\Location;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Models\Vendor;
use App\Services\AssetService;
use Illuminate\Http\Request;

/** Fixed assets register, depreciation, moves, disposal and barcode labels; barcode labels for stock items too. */
class AssetController extends Controller
{
    private function scoped(Request $r)
    {
        $u = $r->user();

        return Asset::query()->when(! $u->isGroupWide() && ! $u->hasPerm('assets.manage'), fn ($q) => $q->where('location_id', $u->location_id));
    }

    public function index(Request $r)
    {
        $q = $this->scoped($r)->with('location', 'custodian')
            ->when($r->filled('location'), fn ($w) => $w->where('location_id', $r->location))
            ->when($r->filled('category'), fn ($w) => $w->where('category', $r->category))
            ->when($r->input('status', 'live') === 'live', fn ($w) => $w->where('status', '!=', 'DISPOSED'), fn ($w) => $w->when($r->status !== 'all', fn ($x) => $x->where('status', $r->status)))
            ->when($r->filled('q'), fn ($w) => $w->where(fn ($x) => $x->where('code', 'like', '%'.$r->q.'%')->orWhere('name', 'like', '%'.$r->q.'%')->orWhere('serial_no', 'like', '%'.$r->q.'%')));
        if ($r->filled('q') && ($hit = (clone $q)->where('code', trim($r->q))->first())) {
            return redirect()->route('assets.show', $hit); // a scanned label opens the asset
        }

        return view('assets.index', [
            'assets' => (clone $q)->orderBy('location_id')->orderBy('code')->paginate(50)->withQueryString(),
            'sum' => AssetService::summary(clone $q),
            'locations' => Location::orderBy('name')->get(['id', 'name']),
            'people' => User::where('status', 'ACTIVE')->where('account_type', 'STAFF')->where('is_super_admin', false)->orderBy('name')->get(['id', 'name', 'employee_code']),
            'vendors' => Vendor::orderBy('name')->get(['id', 'name']),
            'money' => MoneyAccount::where('active', true)->orderBy('name')->get(['id', 'name']),
            'categories' => array_values(array_unique(array_merge(AssetService::CATEGORIES, Asset::whereNotNull('category')->distinct()->pluck('category')->all()))),
            'canManage' => $r->user()->hasPerm('assets.manage'),
            'lastRun' => \App\Models\AssetDepreciation::max('period'),
        ]);
    }

    public function store(Request $r)
    {
        $r->validate(['name' => 'required|string|max:190', 'cost' => 'required|numeric|min:1', 'purchase_date' => 'required|date', 'location_id' => 'required|exists:locations,id', 'useful_life_months' => 'nullable|integer|min:1|max:600', 'copies' => 'nullable|integer|min:1|max:50']);
        $n = max(1, (int) $r->input('copies', 1));
        $first = null;
        for ($i = 0; $i < $n; $i++) {
            $a = AssetService::create($r->user(), $r->only('name', 'category', 'location_id', 'custodian_id', 'vendor_id', 'serial_no', 'purchase_date', 'cost', 'salvage_value', 'useful_life_months', 'method', 'db_rate', 'notes', 'pay') + ['code' => $n === 1 ? $r->input('code') : null]);
            $first ??= $a;
        }

        return redirect()->route('assets.show', $first)->with('ok', $n > 1 ? $n.' assets registered from '.$first->code.'. Print their labels from the register.' : 'Asset '.$first->code.' registered. Print its label and stick it on.');
    }

    public function show(Request $r, Asset $asset)
    {
        abort_unless($this->scoped($r)->whereKey($asset->id)->exists(), 403);

        return view('assets.show', [
            'a' => $asset->load('location', 'custodian', 'vendor', 'depreciations', 'movements.user', 'movements.from', 'movements.to'),
            'locations' => Location::orderBy('name')->get(['id', 'name']),
            'people' => User::where('status', 'ACTIVE')->where('account_type', 'STAFF')->where('is_super_admin', false)->orderBy('name')->get(['id', 'name', 'employee_code']),
            'money' => MoneyAccount::where('active', true)->orderBy('name')->get(['id', 'name']),
            'canManage' => $r->user()->hasPerm('assets.manage'),
            'monthly' => AssetService::monthlyAmount($asset),
        ]);
    }

    public function act(Request $r, Asset $asset)
    {
        $u = $r->user();
        match ($r->input('do')) {
            'transfer' => AssetService::transfer($asset, $u, $r->integer('location_id') ?: null, $r->integer('custodian_id') ?: null, $r->input('note')),
            'status' => AssetService::setStatus($asset, $u, (string) $r->input('status'), $r->input('note')),
            'dispose' => AssetService::dispose($asset, $u, (float) $r->input('amount', 0), $r->integer('money_account_id') ?: null, $r->input('note')),
            'check' => AssetService::check($asset, $u, $r->input('note')),
            default => abort(422),
        };

        return back()->with('ok', 'Saved');
    }

    public function depreciate(Request $r)
    {
        $r->validate(['period' => 'required|date_format:Y-m']);
        $res = AssetService::runUpTo($r->period, $r->user());

        return back()->with('ok', $res['amount'] > 0 ? 'Depreciation booked: ৳'.number_format($res['amount'], 2).' on '.$res['assets'].' asset(s), '.$res['months'].' month(s).' : 'Nothing to depreciate up to '.$r->period.' (already done, or fully depreciated).');
    }

    /** barcode labels: assets (ids[] or all in the current filter) */
    public function labels(Request $r)
    {
        $ids = array_filter(array_map('intval', (array) $r->input('ids', [])));
        $list = $this->scoped($r)->with('location')->when($ids, fn ($q) => $q->whereIn('id', $ids), fn ($q) => $q->where('status', '!=', 'DISPOSED')->when($r->filled('location'), fn ($w) => $w->where('location_id', $r->location)))->orderBy('code')->limit(500)->get();
        $labels = $list->map(fn ($a) => ['code' => $a->code, 'title' => $a->name, 'sub' => trim(($a->location?->name ?? '').($a->serial_no ? ' · SN '.$a->serial_no : '')), 'extra' => $a->purchase_date->format('M Y'), 'qr' => route('assets.show', $a)])->all();

        return view('assets.labels', ['labels' => $labels, 'size' => $r->input('size', '50x30'), 'title' => 'Asset labels', 'kind' => 'asset']);
    }

    /** barcode labels for stock / menu items (code = barcode), n copies each */
    public function itemLabels(Request $r)
    {
        $items = Item::where('active', true)->orderBy('type')->orderBy('category')->orderBy('name')->get(['id', 'code', 'name', 'name_bn', 'type', 'category', 'unit', 'sale_price']);
        $pick = collect((array) $r->input('qty', []))->map(fn ($n) => max(0, min(200, (int) $n)))->filter();
        if ($pick->isEmpty()) {
            return view('assets.item-labels', ['items' => $items]);
        }
        $labels = [];
        foreach ($items->whereIn('id', $pick->keys()->all()) as $it) {
            for ($i = 0; $i < $pick[$it->id]; $i++) {
                $labels[] = ['code' => $it->code, 'title' => $it->name, 'sub' => $it->name_bn, 'extra' => $it->type === 'MENU' && $it->sale_price ? '৳'.number_format($it->sale_price) : $it->unit, 'qr' => null];
            }
        }

        return view('assets.labels', ['labels' => $labels, 'size' => $r->input('size', '50x30'), 'title' => 'Item barcode labels', 'kind' => 'item']);
    }
}
