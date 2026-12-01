@extends('layouts.app')
@section('title', __('Expiry & labels'))
@section('content')
<div class="grid lg:grid-cols-3 gap-4">
  <div class="lg:col-span-2 space-y-3">
    <form method="get" class="card p-3 flex flex-wrap items-end gap-2">
      @if($locs->count() > 1)<div><label class="lbl">{{ __('Location') }}</label><select name="location" class="inp !w-52" onchange="this.form.submit()">@foreach($locs as $l)<option value="{{ $l->id }}" @selected($loc === $l->id)>{{ $l->name }}</option>@endforeach</select></div>@endif
      <div><label class="lbl">{{ __('Show') }}</label><select name="show" class="inp !w-40" onchange="this.form.submit()"><option value="active" @selected($show === 'active')>{{ __('In stock') }}</option><option value="all" @selected($show === 'all')>{{ __('All batches') }}</option></select></div>
    </form>
    <div class="card overflow-x-auto">
      <table class="t text-sm">
        <tr><th>{{ __('Batch') }}</th><th>{{ __('Item') }}</th><th>{{ __('Qty') }}</th><th>{{ __('Produced') }}</th><th>{{ __('Expires') }}</th><th>{{ __('Left') }}</th><th></th></tr>
        @forelse($batches as $b)
          @php($st = $b->state())
          <tr class="{{ $st === 'EXPIRED' ? 'bg-red-50' : ($st === 'SOON' ? 'bg-amber-50' : '') }} {{ in_array($st, ['FINISHED','DISCARDED']) ? 'opacity-50' : '' }}">
            <td class="font-mono text-xs">{{ $b->batch_no }}<div class="text-[10px] text-slate-400">{{ strtolower($b->source) }} · {{ $b->creator?->name }}</div></td>
            <td class="font-medium">{{ $b->item->name }} <span class="text-xs text-slate-400">{{ $b->item->name_bn }}</span></td>
            <td>{{ $b->qty ? rtrim(rtrim(number_format($b->qty, 3), '0'), '.').' '.$b->item->unit : '—' }}</td>
            <td class="whitespace-nowrap">{{ $b->produced_at->format('d M h:i A') }}</td>
            <td class="whitespace-nowrap font-semibold">{{ $b->expires_at?->format('d M h:i A') }}</td>
            <td class="whitespace-nowrap">@if($st === 'EXPIRED')<span class="badge bg-red-600 text-white">{{ __('expired') }}</span>@elseif(in_array($st, ['FINISHED','DISCARDED']))<span class="badge bg-slate-100">{{ strtolower($st) }}</span>@else @php($h = $b->hoursLeft()) <span class="badge {{ $st === 'SOON' ? 'bg-amber-500 text-white' : 'bg-green-100 text-green-800' }}">{{ $h >= 48 ? intdiv($h, 24).' '.__('days') : $h.' h' }}</span>@endif</td>
            <td class="whitespace-nowrap">
              <a href="{{ route('expiry.labels', ['batch' => $b, 'n' => 1]) }}" target="_blank" class="btn btn-light btn-sm">🏷 {{ __('Labels') }}</a>
              @if($b->status === 'ACTIVE')
                <form method="post" action="{{ route('expiry.close', [$b, 'finish']) }}" class="inline">@csrf<button class="btn btn-light btn-sm" title="{{ __('Used up') }}">✓</button></form>
                <form method="post" action="{{ route('expiry.close', [$b, 'discard']) }}" class="inline" onsubmit="return confirm('{{ __('Throw this batch away? It is booked as wastage.') }}')">@csrf<button class="btn btn-light btn-sm text-red-600" title="{{ __('Throw away') }}">🗑</button></form>
              @endif
            </td>
          </tr>
        @empty
          <tr><td colspan="7" class="text-center text-slate-400 py-6">{{ __('No batches yet. Print a label on the right, or finish a production order of an item with an expiry date.') }}</td></tr>
        @endforelse
      </table>
    </div>
  </div>
  <form method="post" action="{{ route('expiry.store') }}" target="_blank" class="card p-4 space-y-3 self-start" x-data="{items:@json($items), id:'', at:'{{ now()->format('Y-m-d\TH:i') }}', exp(){ const it=this.items.find(i=>String(i.id)===String(this.id)); if(!it||!it.shelf_life_hours) return ''; const d=new Date(this.at); d.setHours(d.getHours()+(+it.shelf_life_hours)); return d.toLocaleString('en-GB',{day:'2-digit',month:'short',hour:'2-digit',minute:'2-digit'}) }}">@csrf
    <div class="font-semibold">🏷 {{ __('Print production / expiry labels') }}</div>
    @if(! $items->count())
      <div class="text-sm text-slate-500">{{ __('No item has an expiry date yet. In Company setup → Raw materials & stock, edit an item, tick “Has an expiry date” and set its shelf life.') }}</div>
    @else
    <div><label class="lbl">{{ __('Item') }}</label><select name="item_id" class="inp" x-model="id" required><option value="">—</option><template x-for="i in items" :key="i.id"><option :value="i.id" x-text="i.name+(i.shelf_life_hours ? ' · '+(i.shelf_life_hours>=48 ? Math.round(i.shelf_life_hours/24)+' days' : i.shelf_life_hours+' h') : '')"></option></template></select></div>
    <div><label class="lbl">{{ __('Location') }}</label><select name="location_id" class="inp">@foreach($locs as $l)<option value="{{ $l->id }}" @selected($loc === $l->id)>{{ $l->name }}</option>@endforeach</select></div>
    <div><label class="lbl">{{ __('Production date & time') }}</label><input type="datetime-local" name="produced_at" class="inp" x-model="at" required></div>
    <div class="text-sm" x-show="exp()">{{ __('Expires') }}: <b x-text="exp()"></b></div>
    <div><label class="lbl">{{ __('Expiry (only to change it)') }}</label><input type="datetime-local" name="expires_at" class="inp"></div>
    <div class="grid grid-cols-2 gap-2"><div><label class="lbl">{{ __('Quantity') }}</label><input type="number" step="any" min="0" name="qty" class="inp"></div><div><label class="lbl">{{ __('Number of labels') }}</label><input type="number" min="1" max="200" name="labels" value="1" class="inp" required></div></div>
    <button class="btn btn-primary w-full justify-center">🖨 {{ __('Make batch & print labels') }}</button>
    @endif
  </form>
</div>
@endsection
