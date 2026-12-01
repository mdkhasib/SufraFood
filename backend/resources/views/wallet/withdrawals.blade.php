@extends('layouts.app')
@section('title', __('Wallet withdrawals'))
@section('content')
<div class="flex gap-2 mb-3 text-sm">
  @foreach(['PENDING' => 'Waiting', 'PAID' => 'Paid', 'REJECTED' => 'Rejected', 'ALL' => 'All'] as $k => $v)
    <a href="{{ route('wallet.withdrawals', ['status' => $k]) }}" class="btn btn-sm {{ $status === $k ? 'btn-dark' : 'btn-light' }}">{{ __($v) }}</a>
  @endforeach
  <a href="{{ route('share.rules') }}" class="btn btn-light btn-sm ml-auto">{{ __('Profit share rules') }}</a>
</div>
<div class="card overflow-x-auto">
  <table class="t text-sm">
    <tr><th>{{ __('Request') }}</th><th>{{ __('Employee') }}</th><th class="text-right">৳</th><th>{{ __('Send to') }}</th><th>{{ __('Wallet now') }}</th><th></th></tr>
    @forelse($items as $w)
      <tr>
        <td class="whitespace-nowrap">{{ $w->number }}<div class="text-xs text-slate-400">{{ $w->created_at->format('d M h:i A') }}</div></td>
        <td>{{ $w->user->name }} <span class="text-xs text-slate-400">{{ $w->user->employee_code }} · {{ $w->user->location?->name }}</span></td>
        <td class="text-right font-bold">{{ number_format($w->amount, 2) }}</td>
        <td>{{ $methods[$w->method] ?? $w->method }} <span class="font-mono">{{ $w->account_no }}</span></td>
        <td>৳{{ number_format(\App\Services\WalletService::balance($w->user_id), 2) }}</td>
        <td>
          @if($w->status === 'PENDING')
            <form method="post" action="{{ route('wallet.decide', $w) }}" class="flex flex-wrap gap-1 items-center">@csrf
              <select name="money_account_id" class="inp !w-40 !py-1">@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
              <input name="reference" class="inp !w-28 !py-1" placeholder="TrxID">
              <button name="decision" value="pay" class="btn btn-green btn-sm">✓ {{ __('Paid') }}</button>
              <input name="reason" class="inp !w-28 !py-1" placeholder="{{ __('reason') }}">
              <button name="decision" value="reject" class="btn btn-light btn-sm text-red-600">✕</button>
            </form>
          @else
            {!! \App\Support\Ui::badge($w->status) !!} <span class="text-xs text-slate-500">{{ $w->decider?->name }} {{ $w->decided_at?->format('d M') }} {{ $w->moneyAccount?->name }} {{ $w->reference }} {{ $w->note }}</span>
          @endif
        </td>
      </tr>
    @empty <tr><td colspan="6" class="text-center text-slate-400 py-6">{{ __('Nothing here') }}</td></tr> @endforelse
  </table>
</div>
@endsection
