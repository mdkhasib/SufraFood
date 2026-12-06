@extends('layouts.app')
@section('title', __('My referral sales'))
@section('content')
<div class="grid lg:grid-cols-3 gap-4 mb-4">
  <div class="rounded-2xl p-5 text-white" style="background:linear-gradient(135deg,#7c2d12,#ea580c)">
    <div class="text-xs uppercase tracking-wider opacity-80">{{ $typeName }}</div>
    <div class="text-xl font-bold mt-1">{{ $u->name }}</div>
    <div class="font-mono">{{ $u->phone }}</div>
    <div class="mt-3 flex items-end gap-3"><div class="bg-white p-1.5 rounded-lg" id="myqr"></div><div class="text-xs opacity-90">{{ __('Show this QR (or tell your mobile number) when you eat — you get a discount and commission — or give it to friends & family: they get a discount, you get the commission.') }}</div></div>
  </div>
  <div class="card p-5"><div class="text-xs text-slate-500">{{ __('Wallet balance') }}</div><div class="text-3xl font-bold text-brand-700">৳{{ number_format($balance, 2) }}</div>
    @if($pending > 0)<div class="text-xs text-amber-700">{{ __('Asked to withdraw') }}: ৳{{ number_format($pending, 2) }}</div>@endif
    <a href="{{ route('wallet') }}" class="btn btn-primary btn-sm mt-3">💸 {{ __('Withdraw') }}</a></div>
  <div class="card p-5 grid grid-cols-3 gap-2 text-center">
    <div><div class="text-xs text-slate-500">{{ __('This month') }}</div><div class="text-xl font-bold">৳{{ number_format($tot['month']) }}</div></div>
    <div><div class="text-xs text-slate-500">{{ __('All time') }}</div><div class="text-xl font-bold">৳{{ number_format($tot['all']) }}</div></div>
    <div><div class="text-xs text-slate-500">{{ __('Paid bills') }}</div><div class="text-xl font-bold">{{ $tot['bills'] }}</div></div>
  </div>
</div>
<div class="card overflow-x-auto"><table class="t text-sm">
  <tr><th>{{ __('Bill') }}</th><th>{{ __('Who ate') }}</th><th>{{ __('Branch') }}</th><th>{{ __('When') }}</th><th class="text-right">{{ __('Bill total') }}</th><th class="text-right">{{ __('My commission') }}</th></tr>
  @forelse($sales as $s)
    <tr><td class="font-mono">{{ $s['number'] }}</td><td>{{ $s['mode'] === 'SELF' ? '👤 '.__('Me') : '👨‍👩‍👧 '.__('My guests') }}@if($s['discount'] > 0)<div class="text-xs text-green-700">{{ __('discount') }} ৳{{ number_format($s['discount']) }}</div>@endif</td><td>{{ $s['branch'] }}</td><td>{{ $s['date'] }}</td><td class="text-right">৳{{ number_format($s['total']) }}</td>
      <td class="text-right font-semibold">{{ $s['status'] === 'PAID' ? '৳'.number_format($s['commission'], 2) : __('when paid') }}</td></tr>
  @empty
    <tr><td colspan="6" class="text-slate-500">{{ __('No referral sales yet.') }}</td></tr>
  @endforelse
</table></div>
@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>try{ new QRCode(document.getElementById('myqr'), {text: @js($qr), width: 96, height: 96}) }catch(e){}</script>
@endpush
@endsection
