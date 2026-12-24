@extends('layouts.app')
@section('title', __('Product sales'))
@section('content')
@php($U = \App\Support\Ui::class)
@php($R = $report)
<form class="card p-3 mb-3 flex flex-wrap items-end gap-2 print:hidden" x-data>
  @include('reports._days')
  @if(count($branches) > 1)
  <div><label class="lbl">{{ __('Branch') }}</label><select name="branch" class="inp"><option value="">{{ __('All branches') }}</option>@foreach($branches as $b)<option @selected(request('branch') === $b)>{{ $b }}</option>@endforeach</select></div>
  @endif
  <div><label class="lbl">{{ __('Show by') }}</label><select name="group" class="inp">@foreach(\App\Services\ReportsService::GROUPS as $k => $label)<option value="{{ $k }}" @selected($group === $k)>{{ __($label) }}</option>@endforeach</select></div>
  <button class="btn btn-dark">{{ __('Show') }}</button>
  <button type="button" class="btn btn-light" onclick="window.print()">🖨 {{ __('Print') }}</button>
</form>
<div class="mb-3 flex flex-wrap items-baseline gap-x-3">
  <h2 class="text-lg font-semibold">{{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}</h2>
  <span class="text-sm text-slate-500">{{ __(\App\Services\ReportsService::GROUPS[$group]) }}@if(request('branch')) · {{ request('branch') }}@endif</span>
</div>
<div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Items sold') }}</div><div class="text-2xl font-bold">{{ rtrim(rtrim(number_format($R['qty'], 2), '0'), '.') }}</div></div>
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Item amount') }}</div><div class="text-2xl font-bold">{{ $U::tk($R['amount'], 2) }}</div></div>
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Discount') }}</div><div class="text-2xl font-bold">{{ $U::tk($R['discount'], 2) }}</div></div>
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Bills total') }} · {{ number_format($R['bills']) }} {{ __('bills') }}</div><div class="text-2xl font-bold text-brand-700">{{ $U::tk($R['billed'], 2) }}</div></div>
</div>
<div class="card overflow-x-auto mb-2"><table class="t">
<tr><th>{{ __(\App\Services\ReportsService::GROUPS[$group]) }}</th><th class="text-right">{{ __('Qty') }}</th><th class="text-right">{{ __('Bills') }}</th><th class="text-right">{{ __('Amount') }}</th><th class="text-right">{{ __('Share') }}</th><th class="w-40"></th></tr>
@forelse($R['rows'] as $name => $t)
@php($pct = $R['amount'] > 0 ? $t['amount'] / $R['amount'] * 100 : 0)
<tr><td class="font-semibold">{{ $name }}</td><td class="text-right">{{ rtrim(rtrim(number_format($t['qty'], 2), '0'), '.') }}</td><td class="text-right">{{ number_format($t['bills']) }}</td>
<td class="text-right font-semibold">{{ $U::tk($t['amount'], 2) }}</td><td class="text-right">{{ number_format($pct, 1) }}%</td>
<td><div class="h-2 rounded bg-slate-100"><div class="h-2 rounded bg-brand-500" style="width: {{ min(100, round($pct, 1)) }}%"></div></div></td></tr>
@empty
<tr><td colspan="6" class="text-center text-slate-400 py-6">{{ __('No sales in these days.') }}</td></tr>
@endforelse
@if($R['rows'])
<tr class="font-bold bg-brand-50"><td>{{ __('Total') }}</td><td class="text-right">{{ rtrim(rtrim(number_format($R['qty'], 2), '0'), '.') }}</td><td class="text-right">{{ number_format($R['bills']) }}</td><td class="text-right">{{ $U::tk($R['amount'], 2) }}</td><td class="text-right">100%</td><td></td></tr>
@endif
</table></div>
<p class="text-xs text-slate-500">{{ __('Only paid bills. Item amounts are before discount, VAT and service charge; the bills total is what customers paid.') }}</p>
@endsection
