@extends('layouts.app')
@section('title', __('VAT sales register (Mushak)'))
@section('content')
@php($U = \App\Support\Ui::class)
@php($R = $report)
@php($num = fn ($v) => number_format($v, 2))
<form class="card p-3 mb-3 flex flex-wrap items-end gap-2 print:hidden" x-data>
  @include('reports._days')
  @if(count($branches) > 1)
  <div><label class="lbl">{{ __('Branch') }}</label><select name="branch" class="inp"><option value="">{{ __('All branches') }}</option>@foreach($branches as $b)<option @selected(request('branch') === $b)>{{ $b }}</option>@endforeach</select></div>
  @endif
  <div><label class="lbl">{{ __('Show') }}</label><select name="view" class="inp"><option value="days" @selected($show === 'days')>{{ __('Day by day') }}</option><option value="bills" @selected($show === 'bills')>{{ __('Every bill (invoice)') }}</option></select></div>
  <button class="btn btn-dark">{{ __('Show') }}</button>
  <button type="button" class="btn btn-light" onclick="window.print()">🖨 {{ __('Print') }}</button>
</form>

@if($bin === '')
  <div class="rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-sm p-3 mb-3 print:hidden">{{ __('The company BIN is not entered, so bills print as a normal bill, not the Mushak-6.3 VAT invoice. Enter it in Company settings → Company profile → VAT / BIN number.') }}</div>
@elseif(! $mushakOn)
  <div class="rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-sm p-3 mb-3 print:hidden">{{ __('Mushak-6.3 bill printing is off. Switch it on in Company settings → VAT (Mushak).') }}</div>
@endif

<div class="mb-3 flex flex-wrap items-baseline gap-x-3">
  <h2 class="text-lg font-semibold">{{ __('VAT sales register') }} · {{ $from->format('d M Y') }} – {{ $to->format('d M Y') }}</h2>
  <span class="text-sm text-slate-500">BIN {{ $bin ?: '—' }}@if(request('branch')) · {{ request('branch') }}@endif</span>
</div>
<div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Invoices (paid bills)') }}</div><div class="text-2xl font-bold">{{ number_format($R['count']) }}</div>@if($R['voids'])<div class="text-xs text-slate-400">{{ $R['voids'] }} {{ __('cancelled, not counted') }}</div>@endif</div>
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Value excl. VAT') }}</div><div class="text-2xl font-bold">{{ $U::tk($R['value'], 2) }}</div></div>
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('VAT collected (output tax)') }}</div><div class="text-2xl font-bold text-brand-700">{{ $U::tk($R['vat'], 2) }}</div></div>
  <div class="card p-4"><div class="text-xs text-slate-500">{{ __('Total with VAT') }}</div><div class="text-2xl font-bold">{{ $U::tk($R['total'], 2) }}</div></div>
</div>

<div class="card p-4 mb-4">
  <div class="font-semibold mb-2">{{ __('For the monthly VAT return (Mushak-9.1), sales part') }}</div>
  <table class="t">
    <tr><th>{{ __('VAT rate') }}</th><th class="text-right">{{ __('Invoices') }}</th><th class="text-right">{{ __('Value excl. VAT') }}</th><th class="text-right">{{ __('SD') }}</th><th class="text-right">{{ __('VAT') }}</th></tr>
    @forelse($R['rates'] as $rate => $t)
      <tr><td class="font-semibold">{{ $rate }}%</td><td class="text-right">{{ number_format($t['bills']) }}</td><td class="text-right">{{ $num($t['value']) }}</td><td class="text-right">0.00</td><td class="text-right font-semibold">{{ $num($t['vat']) }}</td></tr>
    @empty
      <tr><td colspan="5" class="text-center text-slate-400 py-4">{{ __('No sales in these days.') }}</td></tr>
    @endforelse
  </table>
</div>

<div class="card overflow-x-auto mb-2">
@if($show === 'bills')
  <table class="t">
    <tr><th>{{ __('Invoice no') }}</th><th>{{ __('Date & time') }}</th><th>{{ __('Branch') }}</th><th>{{ __('Buyer') }}</th><th class="text-right">{{ __('Value excl. VAT') }}</th><th class="text-right">{{ __('SD') }}</th><th class="text-right">{{ __('VAT') }}</th><th class="text-right">{{ __('Total') }}</th><th class="print:hidden"></th></tr>
    @forelse($R['bills'] as $b)
      <tr><td class="font-mono">{{ $b['number'] }}</td><td>{{ $b['at']->format('d/m/Y h:i A') }}</td><td>{{ $b['branch'] }}</td>
        <td>{{ $b['buyer'] ?: '—' }}@if($b['buyer_bin'])<div class="text-xs text-slate-500">BIN {{ $b['buyer_bin'] }}</div>@endif</td>
        <td class="text-right">{{ $num($b['value']) }}</td><td class="text-right">0.00</td><td class="text-right">{{ $num($b['vat']) }} <span class="text-xs text-slate-400">{{ rtrim(rtrim(number_format($b['rate'], 1), '0'), '.') }}%</span></td><td class="text-right font-semibold">{{ $num($b['total']) }}</td>
        <td class="print:hidden"><a href="{{ route('pos.receipt', $b['id']) }}" target="_blank" class="text-brand-700 text-xs">{{ __('Mushak-6.3') }} ↗</a></td></tr>
    @empty
      <tr><td colspan="9" class="text-center text-slate-400 py-6">{{ __('No sales in these days.') }}</td></tr>
    @endforelse
    @if($R['bills'])<tr class="font-bold bg-brand-50"><td colspan="4">{{ __('Total') }}</td><td class="text-right">{{ $num($R['value']) }}</td><td class="text-right">0.00</td><td class="text-right">{{ $num($R['vat']) }}</td><td class="text-right">{{ $num($R['total']) }}</td><td class="print:hidden"></td></tr>@endif
  </table>
@else
  <table class="t">
    <tr><th>{{ __('Day') }}</th><th class="text-right">{{ __('Invoices') }}</th><th class="text-right">{{ __('Value excl. VAT') }}</th><th class="text-right">{{ __('SD') }}</th><th class="text-right">{{ __('VAT') }}</th><th class="text-right">{{ __('Total') }}</th></tr>
    @forelse($R['days'] as $day => $t)
      <tr><td class="font-semibold">{{ \Illuminate\Support\Carbon::parse($day)->format('d M Y, D') }}</td><td class="text-right">{{ number_format($t['bills']) }}</td><td class="text-right">{{ $num($t['value']) }}</td><td class="text-right">0.00</td><td class="text-right">{{ $num($t['vat']) }}</td><td class="text-right font-semibold">{{ $num($t['total']) }}</td></tr>
    @empty
      <tr><td colspan="6" class="text-center text-slate-400 py-6">{{ __('No sales in these days.') }}</td></tr>
    @endforelse
    @if($R['days'])<tr class="font-bold bg-brand-50"><td>{{ __('Total') }}</td><td class="text-right">{{ number_format($R['count']) }}</td><td class="text-right">{{ $num($R['value']) }}</td><td class="text-right">0.00</td><td class="text-right">{{ $num($R['vat']) }}</td><td class="text-right">{{ $num($R['total']) }}</td></tr>@endif
  </table>
@endif
</div>
<p class="text-xs text-slate-500">{{ __('Only paid POS bills. Value excl. VAT = item amount − discount + service charge; VAT is charged on it. Supplementary duty (SD) is 0 on restaurant food. Check the rate and the return with your VAT consultant before filing.') }}</p>
@endsection
