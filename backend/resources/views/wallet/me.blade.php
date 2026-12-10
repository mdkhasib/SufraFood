@extends('layouts.app')
@section('title', __('My wallet'))
@section('content')
@if($meal['on'])
<div class="card p-4 mb-4 border-2 border-amber-300 bg-amber-50">
  <div class="flex flex-wrap items-baseline gap-x-6 gap-y-1">
    <div class="font-semibold">🍽 {{ __('Today’s food allowance') }} · {{ now()->format('d M') }}</div>
    <div class="text-sm">{{ __('Allowance') }} <b>৳{{ number_format($meal['allowance']) }}</b></div>
    <div class="text-sm">{{ __('Eaten') }} <b>৳{{ number_format($meal['used']) }}</b></div>
    <div class="text-lg font-bold text-amber-800">{{ __('Left') }} ৳{{ number_format($meal['left']) }}</div>
  </div>
  <div class="h-2 rounded bg-amber-200 mt-2 overflow-hidden"><div class="h-2 bg-amber-600" style="width: {{ $meal['allowance'] > 0 ? min(100, round($meal['used'] / $meal['allowance'] * 100)) : 100 }}%"></div></div>
  @foreach($meal['meals'] as $m)<div class="text-sm mt-1 flex gap-2"><span class="text-slate-500">{{ $m['at'] }}</span><span class="flex-1">{{ $m['items'] }}</span><b>৳{{ number_format($m['amount']) }}</b></div>@endforeach
  <div class="text-xs text-slate-500 mt-2">{{ __('This is not wallet money: it starts again every day and nothing is carried forward.') }}</div>
</div>
@endif
<div class="grid lg:grid-cols-3 gap-4">
  <div class="space-y-4">
    <div class="card p-5 bg-gradient-to-br from-emerald-600 to-emerald-800 text-white">
      <div class="text-sm opacity-80">{{ __('Wallet balance') }}</div>
      <div class="text-3xl font-bold">৳{{ number_format($balance, 2) }}</div>
      @if($pending > 0)<div class="text-xs mt-1 opacity-80">{{ __('Asked to withdraw') }}: ৳{{ number_format($pending, 2) }}</div>@endif
      <div class="text-xs mt-2 opacity-80">{{ __('You earn when products with profit share are sold: on the orders you take and on your role at the branch.') }}</div>
    </div>
    <form method="post" action="{{ route('wallet.request') }}" class="card p-4 space-y-3">@csrf
      <div class="font-semibold">💸 {{ __('Withdraw') }}</div>
      <div><label class="lbl">{{ __('Amount ৳') }} <span class="text-slate-400">(min ৳{{ number_format($min) }})</span></label><input name="amount" type="number" step="any" min="{{ $min }}" max="{{ max(0, $balance - $pending) }}" class="inp" required></div>
      <div><label class="lbl">{{ __('Send to') }}</label><select name="method" class="inp">@foreach($methods as $k => $v)<option value="{{ $k }}">{{ __($v) }}{{ $k === 'BKASH' && $u->payout_bkash ? ' · '.$u->payout_bkash : '' }}{{ $k === 'NAGAD' && $u->payout_nagad ? ' · '.$u->payout_nagad : '' }}</option>@endforeach</select></div>
      <div class="text-xs text-slate-500">{{ __('The number comes from your profile.') }} <a href="{{ route('profile') }}" class="text-brand-700 font-semibold">{{ __('Edit payout accounts') }}</a></div>
      <button class="btn btn-primary w-full justify-center" @disabled($balance - $pending < $min)>{{ __('Ask accounts to pay') }}</button>
    </form>
    <div class="card overflow-hidden">
      <div class="px-4 py-2 font-semibold border-b">{{ __('My withdrawals') }}</div>
      @forelse($requests as $w)
        <div class="px-4 py-2 border-b last:border-0 text-sm flex items-center gap-2">
          <div class="flex-1"><b>৳{{ number_format($w->amount) }}</b> · {{ $methods[$w->method] ?? $w->method }} {{ $w->account_no }}<div class="text-xs text-slate-400">{{ $w->number }} · {{ $w->created_at->format('d M h:i A') }}@if($w->reference) · ref {{ $w->reference }}@endif @if($w->note) · {{ $w->note }}@endif</div></div>
          {!! \App\Support\Ui::badge($w->status) !!}
          @if($w->status === 'PENDING')<form method="post" action="{{ route('wallet.cancel', $w) }}">@csrf<button class="btn btn-light btn-sm">✕</button></form>@endif
        </div>
      @empty <div class="px-4 py-4 text-sm text-slate-400">{{ __('None yet') }}</div> @endforelse
    </div>
  </div>
  <div class="lg:col-span-2 card overflow-x-auto">
    <div class="px-4 py-2 font-semibold border-b">{{ __('Wallet history') }}</div>
    <table class="t text-sm">
      <tr><th>{{ __('When') }}</th><th>{{ __('What') }}</th><th class="text-right">৳</th></tr>
      @forelse($entries as $e)
        <tr><td class="whitespace-nowrap">{{ $e->created_at->format('d M h:i A') }}</td><td>{{ ['SHARE' => '🍽 Profit share', 'WITHDRAWAL' => '💸 Withdrawal', 'REVERSAL' => '↩ Reversal', 'ADJUSTMENT' => '✎ Adjustment'][$e->type] ?? $e->type }} <span class="text-xs text-slate-500">{{ $e->note }}</span></td>
          <td class="text-right font-semibold {{ $e->amount < 0 ? 'text-red-600' : 'text-green-700' }}">{{ $e->amount < 0 ? '−' : '+' }}{{ number_format(abs($e->amount), 2) }}</td></tr>
      @empty <tr><td colspan="3" class="text-center text-slate-400 py-6">{{ __('Nothing yet') }}</td></tr> @endforelse
    </table>
  </div>
</div>
@endsection
