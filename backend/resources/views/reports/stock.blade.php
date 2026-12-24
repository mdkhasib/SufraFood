@extends('layouts.app')
@section('title', __('Stock summary'))
@section('content')
@php($U = \App\Support\Ui::class)
@php($n = fn ($q) => $q == 0 ? '–' : rtrim(rtrim(number_format($q, 3), '0'), '.'))
<form class="card p-3 mb-3 flex flex-wrap items-end gap-2 print:hidden" x-data>
  @include('reports._days')
  <div><label class="lbl">{{ __('Place') }}</label><select name="location" class="inp">@foreach($places as $pl)<option value="{{ $pl->id }}" @selected($place?->id === $pl->id)>{{ $pl->name }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('Category') }}</label><select name="category" class="inp"><option value="">{{ __('All') }}</option>@foreach($categories as $c)<option @selected(request('category') === $c)>{{ $c }}</option>@endforeach</select></div>
  <button class="btn btn-dark">{{ __('Show') }}</button>
  <button type="button" class="btn btn-light" onclick="window.print()">🖨 {{ __('Print') }}</button>
</form>
<div class="mb-3 flex flex-wrap items-baseline gap-x-3">
  <h2 class="text-lg font-semibold">{{ $place?->name }} · {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}</h2>
  <span class="text-sm text-slate-500">{{ __('Opening value') }} <b>{{ $U::tk($report['opening_value'], 2) }}</b> → {{ __('closing value') }} <b class="text-brand-700">{{ $U::tk($report['value'], 2) }}</b></span>
</div>
<div class="card overflow-x-auto mb-2"><table class="t">
<tr><th>{{ __('Item') }}</th><th class="text-right">{{ __('Opening') }}</th><th class="text-right">{{ __('Received') }}</th><th class="text-right">{{ __('Produced') }}</th><th class="text-right">{{ __('Used / sold') }}</th>
<th class="text-right">{{ __('Wasted') }}</th><th class="text-right">{{ __('Sent out') }}</th><th class="text-right">{{ __('Adjusted') }}</th><th class="text-right">{{ __('Closing') }}</th><th class="text-right">{{ __('Price') }}</th><th class="text-right">{{ __('Value') }}</th></tr>
@forelse($report['rows'] as $r)
<tr><td><span class="font-semibold">{{ $r['item'] }}</span> <span class="text-xs text-slate-400">{{ $r['unit'] }}@if($r['category']) · {{ $r['category'] }}@endif</span></td>
<td class="text-right">{{ $n($r['opening']) }}</td><td class="text-right">{{ $n($r['received']) }}</td><td class="text-right">{{ $n($r['produced']) }}</td><td class="text-right">{{ $n($r['used']) }}</td>
<td class="text-right {{ $r['wasted'] > 0 ? 'text-red-600' : '' }}">{{ $n($r['wasted']) }}</td><td class="text-right">{{ $n($r['sent']) }}</td><td class="text-right">{{ $n($r['adjusted']) }}</td>
<td class="text-right font-semibold {{ $r['closing'] < 0 ? 'text-red-600' : '' }}">{{ $n($r['closing']) }}</td><td class="text-right">{{ $U::tk($r['price'], 2) }}</td><td class="text-right font-semibold">{{ $U::tk($r['value'], 2) }}</td></tr>
@empty
<tr><td colspan="11" class="text-center text-slate-400 py-6">{{ __('No stock here in these days.') }}</td></tr>
@endforelse
@if($report['rows'])<tr class="font-bold bg-brand-50"><td colspan="10">{{ __('Total value') }}</td><td class="text-right">{{ $U::tk($report['value'], 2) }}</td></tr>@endif
</table></div>
<p class="text-xs text-slate-500">{{ __('Value at each item’s last buying price.') }}</p>
@endsection
