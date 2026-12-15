@extends('layouts.app')
@section('title', __('Backup of bill').' '.$s->number)
@section('content')
@php($U = \App\Support\Ui::class)
<a href="{{ route('backup.index') }}" class="btn btn-light btn-sm mb-3">← {{ __('Sales backup') }}</a>
@foreach(array_merge([['data' => $s->data, 'until' => null]], array_reverse($s->earlier ?? [])) as $v)
@php($d = $v['data'])
<div class="card p-4 mb-3 max-w-2xl">
  @if($v['until'])<div class="text-xs text-amber-700 mb-1">{{ __('As it was until') }} {{ \Illuminate\Support\Carbon::parse($v['until'])->setTimezone(config('app.timezone'))->format('d M Y h:i A') }}</div>@endif
  <div class="flex items-center gap-2"><b class="text-lg">{{ $d['number'] }}</b>{!! $U::badge($d['status']) !!}<span class="text-sm text-slate-500 ml-auto">{{ $s->sold_at?->format('d M Y h:i A') }}</span></div>
  <div class="text-sm text-slate-600">{{ collect([$d['branch'] ?? null, $d['cashier'] ?? null, str_replace('_', ' ', $d['order_type'] ?? ''), $d['table'] ?? null, $d['customer_name'] ?? null, $d['customer_phone'] ?? null, $d['staff'] ?? null, $d['void_reason'] ?? null])->filter()->join(' · ') }}</div>
  <table class="t mt-3"><tr><th>{{ __('Item') }}</th><th>{{ __('Qty') }}</th><th>{{ __('Price') }}</th><th>{{ __('Total') }}</th></tr>
  @foreach($d['lines'] ?? [] as $l)<tr><td>{{ $l['name'] ?? $l['code'] ?? '' }}</td><td>{{ (float) ($l['qty'] ?? 0) }}</td><td>{{ $U::tk($l['price'] ?? 0, 2) }}</td><td>{{ $U::tk($l['total'] ?? 0, 2) }}</td></tr>@endforeach</table>
  <div class="text-sm mt-3 space-y-1 max-w-xs ml-auto">
    @foreach(['Subtotal' => 'subtotal', 'Discount' => 'discount', 'Service charge' => 'service_charge', 'VAT' => 'vat'] as $label => $k)<div class="flex justify-between"><span>{{ __($label) }}</span><span>{{ $U::tk($d[$k] ?? 0, 2) }}</span></div>@endforeach
    <div class="flex justify-between font-bold border-t pt-1"><span>{{ __('Total') }}</span><span>{{ $U::tk($d['total'] ?? 0, 2) }}</span></div>
    @foreach($d['payments'] ?? [] as $p)<div class="flex justify-between text-slate-500"><span>{{ $p['method'] ?? '' }} {{ $p['reference'] ?? '' }}</span><span>{{ $U::tk($p['amount'] ?? 0, 2) }}</span></div>@endforeach
  </div>
</div>
@endforeach
@endsection
