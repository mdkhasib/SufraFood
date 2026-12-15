@extends('layouts.app')
@section('title', __('Sales backup'))
@section('content')
@php($U = \App\Support\Ui::class)
<div class="text-sm text-slate-600 mb-3">{{ __('Copies of the main server’s bills. They are only kept here: this server’s own sales, stock and accounts are not changed.') }}</div>
@forelse($sources as $s)
@php($missing = $s->main_bills - $s->sales_count)
<div class="card p-4 mb-3 flex flex-wrap items-center gap-x-6 gap-y-2">
  <div><div class="font-semibold">{{ $s->name ?: __('Main server') }}</div><div class="text-xs text-slate-500">{{ __('last received') }} {{ $s->last_at?->format('d M Y h:i A') }}</div></div>
  <div class="text-sm">{{ __('Kept here') }}: <b>{{ number_format($s->sales_count) }}</b> {{ __('bills') }} · <b>{{ $U::tk($s->kept_total ?? 0, 2) }}</b></div>
  <div class="text-sm">{{ __('Main server had') }}: <b>{{ number_format($s->main_bills) }}</b> {{ __('bills') }} · <b>{{ $U::tk($s->main_total, 2) }}</b></div>
  <div class="ml-auto text-sm font-semibold {{ $missing <= 0 ? 'text-green-700' : 'text-amber-700' }}">{{ $missing <= 0 ? '✓ '.__('Complete') : '⚠ '.number_format($missing).' '.__('bills not received yet') }}</div>
</div>
@empty
<div class="card p-6 text-center text-slate-500 mb-3">{{ __('Nothing received yet. On the main server, open Company settings → Backup server, enter this server’s address and key, then press the backup icon on the POS.') }}</div>
@endforelse
<form class="card p-3 mb-3 flex flex-wrap items-end gap-2">
  <div><label class="lbl">{{ __('From') }}</label><input type="date" name="from" value="{{ request('from') }}" class="inp"></div>
  <div><label class="lbl">{{ __('To') }}</label><input type="date" name="to" value="{{ request('to') }}" class="inp"></div>
  <div><label class="lbl">{{ __('Branch') }}</label><select name="branch" class="inp"><option value="">{{ __('All') }}</option>@foreach($branches as $b)<option @selected(request('branch') === $b)>{{ $b }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('Bill no.') }}</label><input name="q" value="{{ request('q') }}" class="inp !w-36"></div>
  <button class="btn btn-dark">{{ __('Show') }}</button>
  <a href="{{ route('backup.csv', request()->only('from', 'to', 'branch', 'q')) }}" class="btn btn-light">⬇ CSV</a>
  <div class="ml-auto text-sm">{{ number_format($paid) }} {{ __('sales') }} · <b class="text-lg">{{ $U::tk($total, 2) }}</b></div>
</form>
<div class="card overflow-x-auto"><table class="t">
<tr><th>{{ __('Bill') }}</th><th>{{ __('Branch') }}</th><th>{{ __('Cashier') }}</th><th>{{ __('Type') }}</th><th>{{ __('Total') }}</th><th>{{ __('Status') }}</th><th></th></tr>
@foreach($sales as $s)
<tr><td class="font-semibold">{{ $s->number }}<div class="text-xs font-normal text-slate-400">{{ $s->sold_at?->format('d M Y h:i A') }}</div></td><td>{{ $s->branch }}</td><td>{{ $s->cashier }}</td><td>{{ str_replace('_', ' ', (string) $s->order_type) }}</td>
<td class="font-semibold">{{ $U::tk($s->total, 2) }}</td><td>{!! $U::badge($s->status) !!}@if($s->earlier)<span class="text-xs text-amber-700"> {{ __('changed later') }}</span>@endif</td><td><a href="{{ route('backup.show', $s) }}" class="btn btn-light btn-sm">{{ __('Open') }}</a></td></tr>
@endforeach
</table></div>
<div class="mt-3">{{ $sales->links() }}</div>
@endsection
