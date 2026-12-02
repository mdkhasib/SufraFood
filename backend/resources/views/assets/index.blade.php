@extends('layouts.app')
@section('title', __('Fixed assets'))
@section('content')
<div x-data="{add:false, method:'SL', sel:[]}">
<div class="grid grid-cols-2 md:grid-cols-5 gap-3 mb-4">
  <div class="card p-3"><div class="text-xs text-slate-500">{{ __('Assets in use') }}</div><div class="text-2xl font-bold">{{ $sum['count'] }}</div></div>
  <div class="card p-3"><div class="text-xs text-slate-500">{{ __('Cost') }}</div><div class="text-xl font-bold">৳{{ number_format($sum['cost']) }}</div></div>
  <div class="card p-3"><div class="text-xs text-slate-500">{{ __('Depreciated so far') }}</div><div class="text-xl font-bold">৳{{ number_format($sum['accumulated']) }}</div></div>
  <div class="card p-3"><div class="text-xs text-slate-500">{{ __('Book value now') }}</div><div class="text-xl font-bold text-brand-700">৳{{ number_format($sum['book']) }}</div></div>
  <div class="card p-3"><div class="text-xs text-slate-500">{{ __('Under repair / lost') }}</div><div class="text-xl font-bold">{{ $sum['repair'] }} / <span class="{{ $sum['lost'] ? 'text-red-600' : '' }}">{{ $sum['lost'] }}</span></div></div>
</div>

<div class="card p-3 mb-4 flex flex-wrap items-end gap-2">
  <form class="flex flex-wrap items-end gap-2">
    <div><label class="lbl">{{ __('Scan / search') }}</label><input name="q" value="{{ request('q') }}" class="inp !w-52" placeholder="AST-00001, name, serial…" autofocus></div>
    <div><label class="lbl">{{ __('Location') }}</label><select name="location" class="inp !w-44"><option value="">{{ __('All') }}</option>@foreach($locations as $l)<option value="{{ $l->id }}" @selected(request('location') == $l->id)>{{ $l->name }}</option>@endforeach</select></div>
    <div><label class="lbl">{{ __('Category') }}</label><select name="category" class="inp !w-44"><option value="">{{ __('All') }}</option>@foreach($categories as $c)<option @selected(request('category') === $c)>{{ $c }}</option>@endforeach</select></div>
    <div><label class="lbl">{{ __('Status') }}</label><select name="status" class="inp !w-40">
      <option value="live" @selected(request('status', 'live') === 'live')>{{ __('Not disposed') }}</option>
      @foreach(\App\Services\AssetService::STATUS as $k => $v)<option value="{{ $k }}" @selected(request('status') === $k)>{{ __($v) }}</option>@endforeach
      <option value="all" @selected(request('status') === 'all')>{{ __('Everything') }}</option></select></div>
    <button class="btn btn-dark">{{ __('Show') }}</button>
  </form>
  <div class="ml-auto flex flex-wrap gap-2">
    <a class="btn btn-light" :href="'{{ route('assets.labels') }}?'+(sel.length ? sel.map(i=>'ids[]='+i).join('&') : 'location={{ request('location') }}')" target="_blank">🏷 <span x-text="sel.length ? '{{ __('Print labels') }} ('+sel.length+')' : '{{ __('Print all labels') }}'"></span></a>
    <a class="btn btn-light" href="{{ route('assets.item_labels') }}">🏷 {{ __('Stock item barcodes') }}</a>
    @if($canManage)<button class="btn btn-primary" @click="add=!add">+ {{ __('Register asset') }}</button>@endif
  </div>
</div>

@if($canManage)
<form method="post" action="{{ route('assets.store') }}" class="card p-4 mb-4 grid md:grid-cols-4 gap-3" x-show="add" x-cloak>@csrf
  <div class="md:col-span-2"><label class="lbl">{{ __('Name') }} *</label><input name="name" class="inp" required placeholder="e.g. Deep freezer 500L"></div>
  <div><label class="lbl">{{ __('Category') }}</label><input name="category" list="cats" class="inp"><datalist id="cats">@foreach($categories as $c)<option>{{ $c }}</option>@endforeach</datalist></div>
  <div><label class="lbl">{{ __('Code (empty = next AST number)') }}</label><input name="code" class="inp" placeholder="AST-…"></div>
  <div><label class="lbl">{{ __('Location') }} *</label><select name="location_id" class="inp" required>@foreach($locations as $l)<option value="{{ $l->id }}">{{ $l->name }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('In the care of') }}</label><select name="custodian_id" class="inp"><option value="">—</option>@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->name }} ({{ $p->employee_code }})</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('Vendor') }}</label><select name="vendor_id" class="inp"><option value="">—</option>@foreach($vendors as $v)<option value="{{ $v->id }}">{{ $v->name }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('Serial no') }}</label><input name="serial_no" class="inp"></div>
  <div><label class="lbl">{{ __('Bought on') }} *</label><input type="date" name="purchase_date" value="{{ today()->toDateString() }}" class="inp" required></div>
  <div><label class="lbl">{{ __('Cost ৳') }} *</label><input type="number" step="any" name="cost" class="inp" required></div>
  <div><label class="lbl">{{ __('Scrap value at the end ৳') }}</label><input type="number" step="any" name="salvage_value" value="0" class="inp"></div>
  <div><label class="lbl">{{ __('Useful life (months)') }}</label><input type="number" name="useful_life_months" value="60" class="inp"></div>
  <div><label class="lbl">{{ __('Depreciation') }}</label><select name="method" x-model="method" class="inp"><option value="SL">{{ __('Straight line (same every month)') }}</option><option value="DB">{{ __('Declining balance (% a year)') }}</option></select></div>
  <div x-show="method==='DB'"><label class="lbl">{{ __('Rate % a year') }}</label><input type="number" step="any" name="db_rate" value="20" class="inp"></div>
  <div><label class="lbl">{{ __('Accounts') }}</label><select name="pay" class="inp">
    <option value="NONE">{{ __('Only register (no accounting entry)') }}</option>
    <option value="OPENING">{{ __('Already owned (opening balance)') }}</option>
    @foreach($money as $m)<option value="{{ $m->id }}">{{ __('Paid now from') }} {{ $m->name }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('How many identical') }}</label><input type="number" name="copies" value="1" min="1" max="50" class="inp"></div>
  <div class="md:col-span-4"><label class="lbl">{{ __('Notes') }}</label><input name="notes" class="inp"></div>
  <div class="md:col-span-4"><button class="btn btn-primary">{{ __('Save asset') }}</button></div>
</form>

<form method="post" action="{{ route('assets.depreciate') }}" class="card p-3 mb-4 flex flex-wrap items-end gap-2 text-sm" onsubmit="return confirm(@js(__('Book depreciation for every asset up to this month? Months already done are skipped.')))">@csrf
  <div><label class="lbl">{{ __('Book depreciation up to') }}</label><input type="month" name="period" value="{{ now()->subMonth()->format('Y-m') }}" max="{{ now()->format('Y-m') }}" class="inp"></div>
  <button class="btn btn-dark">📉 {{ __('Run depreciation') }}</button>
  <span class="text-slate-500">{{ __('Last month booked') }}: <b>{{ $lastRun ?? '—' }}</b> · {{ __('it also runs by itself on the 1st of every month (Company settings).') }}</span>
</form>
@endif

<div class="card overflow-x-auto"><table class="t text-sm">
  <tr><th><input type="checkbox" @change="sel = $event.target.checked ? @js($assets->pluck('id')) : []"></th><th>{{ __('Code') }}</th><th>{{ __('Asset') }}</th><th>{{ __('Location / with') }}</th><th>{{ __('Bought') }}</th><th class="text-right">{{ __('Cost') }}</th><th class="text-right">{{ __('Depreciated') }}</th><th class="text-right">{{ __('Book value') }}</th><th>{{ __('Status') }}</th></tr>
  @forelse($assets as $a)
    <tr>
      <td><input type="checkbox" :value="{{ $a->id }}" x-model.number="sel"></td>
      <td class="font-mono font-semibold whitespace-nowrap"><a href="{{ route('assets.show', $a) }}" class="text-brand-700">{{ $a->code }}</a></td>
      <td><a href="{{ route('assets.show', $a) }}" class="font-semibold">{{ $a->name }}</a><div class="text-xs text-slate-500">{{ $a->category }}{{ $a->serial_no ? ' · SN '.$a->serial_no : '' }}</div></td>
      <td>{{ $a->location?->name }}<div class="text-xs text-slate-500">{{ $a->custodian?->name }}</div></td>
      <td class="whitespace-nowrap">{{ $a->purchase_date->format('d M Y') }}</td>
      <td class="text-right">৳{{ number_format($a->cost) }}</td><td class="text-right">৳{{ number_format($a->accumulated) }}</td><td class="text-right font-semibold">৳{{ number_format($a->bookValue()) }}</td>
      <td>{!! \App\Support\Ui::badge($a->status) !!}</td>
    </tr>
  @empty
    <tr><td colspan="9" class="text-slate-500">{{ __('No assets yet.') }} @if($canManage){{ __('Press “Register asset”.') }}@endif</td></tr>
  @endforelse
</table></div>
<div class="mt-3">{{ $assets->links() }}</div>
</div>
@endsection
