@extends('layouts.app')
@section('title', __('Branch sales report'))
@section('content')
@php($U = \App\Support\Ui::class)
@php($R = $report)
@php($money = fn ($n) => $U::tk($n, 2))
<form class="card p-3 mb-3 flex flex-wrap items-end gap-2 print:hidden" x-data>
  <div><label class="lbl">{{ __('Month') }}</label><input type="month" name="month" value="{{ $month }}" class="inp !w-44" @change="$el.form.from.value='';$el.form.to.value='';$el.form.submit()"></div>
  <div class="text-xs text-slate-400 pb-2.5">{{ __('or') }}</div>
  <div><label class="lbl">{{ __('From') }}</label><input type="date" name="from" value="{{ $month ? '' : $from->toDateString() }}" class="inp"></div>
  <div><label class="lbl">{{ __('To') }}</label><input type="date" name="to" value="{{ $month ? '' : $to->toDateString() }}" class="inp"></div>
  @if(count($branches) > 1)
  <div><label class="lbl">{{ __('Branch') }}</label><select name="branch" class="inp"><option value="">{{ __('All branches') }}</option>@foreach($branches as $b)<option @selected(request('branch') === $b)>{{ $b }}</option>@endforeach</select></div>
  @endif
  @if($isBackup)
  <div><label class="lbl">{{ __('Sales of') }}</label><select name="source" class="inp">
    <option value="backup" @selected($source === 'backup')>{{ __('Received from the main server') }}</option>
    <option value="own" @selected($source === 'own')>{{ __('This server’s own POS') }}</option></select></div>
  @endif
  <button class="btn btn-dark">{{ __('Show') }}</button>
  <button type="button" class="btn btn-light" onclick="window.print()">🖨 {{ __('Print') }}</button>
</form>

<div class="mb-3 flex flex-wrap items-baseline gap-x-3">
  <h2 class="text-lg font-semibold">{{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}</h2>
  <span class="text-sm text-slate-500">{{ $source === 'backup' ? __('Bills received from the main server') : __('POS bills of this server') }}@if(request('branch')) · {{ request('branch') }}@endif</span>
</div>

<div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3 mb-4">
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Total sales') }}</div><div class="text-2xl font-bold text-brand-700">{{ $money($R['total']['total']) }}</div><div class="text-xs text-slate-500">{{ number_format($R['total']['bills']) }} {{ __('bills') }}</div></div>
  @foreach($R['methods'] as $m)
  <div class="card p-4"><div class="text-xs text-slate-500">{{ $m }}</div><div class="text-xl font-bold">{{ $money($R['total']['pay'][$m] ?? 0) }}</div></div>
  @endforeach
</div>

<div class="card overflow-x-auto mb-4"><table class="t">
<tr><th>{{ __('Branch') }}</th><th class="text-right">{{ __('Bills') }}</th>@foreach($R['methods'] as $m)<th class="text-right">{{ $m }}</th>@endforeach<th class="text-right">{{ __('Discount') }}</th><th class="text-right">{{ __('VAT') }}</th><th class="text-right">{{ __('Total sales') }}</th></tr>
@forelse($R['rows'] as $name => $t)
<tr><td class="font-semibold">{{ $name }}</td><td class="text-right">{{ number_format($t['bills']) }}</td>@foreach($R['methods'] as $m)<td class="text-right">{{ $money($t['pay'][$m] ?? 0) }}</td>@endforeach
<td class="text-right">{{ $money($t['discount']) }}</td><td class="text-right">{{ $money($t['vat']) }}</td><td class="text-right font-bold">{{ $money($t['total']) }}</td></tr>
@empty
<tr><td colspan="{{ count($R['methods']) + 5 }}" class="text-center text-slate-400 py-6">{{ __('No sales in these days.') }}</td></tr>
@endforelse
@if($R['rows'])
<tr class="font-bold bg-brand-50"><td>{{ __('Total') }}</td><td class="text-right">{{ number_format($R['total']['bills']) }}</td>@foreach($R['methods'] as $m)<td class="text-right">{{ $money($R['total']['pay'][$m] ?? 0) }}</td>@endforeach
<td class="text-right">{{ $money($R['total']['discount']) }}</td><td class="text-right">{{ $money($R['total']['vat']) }}</td><td class="text-right">{{ $money($R['total']['total']) }}</td></tr>
@endif
</table></div>

@if($R['days'])
<h3 class="font-semibold mb-2">{{ __('Day by day') }}</h3>
<div class="card overflow-x-auto mb-3"><table class="t">
<tr><th>{{ __('Date') }}</th><th class="text-right">{{ __('Bills') }}</th>@foreach($R['methods'] as $m)<th class="text-right">{{ $m }}</th>@endforeach<th class="text-right">{{ __('Total sales') }}</th></tr>
@foreach($R['days'] as $day => $t)
<tr><td>{{ \Illuminate\Support\Carbon::parse($day)->format('D, d M Y') }}</td><td class="text-right">{{ number_format($t['bills']) }}</td>@foreach($R['methods'] as $m)<td class="text-right">{{ $money($t['pay'][$m] ?? 0) }}</td>@endforeach<td class="text-right font-semibold">{{ $money($t['total']) }}</td></tr>
@endforeach
<tr class="font-bold bg-brand-50"><td>{{ __('Total') }}</td><td class="text-right">{{ number_format($R['total']['bills']) }}</td>@foreach($R['methods'] as $m)<td class="text-right">{{ $money($R['total']['pay'][$m] ?? 0) }}</td>@endforeach<td class="text-right">{{ $money($R['total']['total']) }}</td></tr>
</table></div>
@endif
<p class="text-xs text-slate-500">{{ __('Only paid bills are sales.') }}@if($R['cancelled'] || $R['staff_meals']) {{ __('Not counted') }}: {{ $R['cancelled'] }} {{ __('cancelled') }} · {{ $R['staff_meals'] }} {{ __('staff meal') }}.@endif</p>
@endsection
