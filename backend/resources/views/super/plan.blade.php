@extends('layouts.app')
@section('title', __('Start-up plan'))
@section('content')
@php($U = \App\Support\Ui::class)
<div class="card p-4 mb-4 text-sm text-slate-600">
  <b class="text-slate-800">{{ __('Start the software one part at a time.') }}</b>
  {{ __('Begin with POS. Start the next part when the team is ready: every part you start later links itself to the parts already running, from its start day. Pausing a part hides it; its data is kept.') }}
  <a href="{{ route('super.features') }}" class="text-brand-700 underline">{{ __('Single features') }} →</a>
</div>

<ol class="space-y-3">
@foreach($stages as $s)
  <li class="card overflow-hidden">
    <div class="p-4 flex flex-wrap items-start gap-4 {{ $s['running'] ? 'bg-green-50' : '' }}">
      <div class="h-9 w-9 shrink-0 rounded-full grid place-items-center font-bold {{ $s['running'] ? 'bg-green-600 text-white' : 'bg-slate-200 text-slate-600' }}">{{ $s['running'] ? '✓' : $loop->iteration }}</div>
      <div class="flex-1 min-w-[260px]">
        <div class="flex flex-wrap items-baseline gap-x-3">
          <h3 class="font-semibold text-lg">{{ __($s['name']) }}</h3>
          @if($s['running'])<span class="badge bg-green-100 text-green-800">{{ __('Running') }}@if($s['since']) · {{ __('since') }} {{ $s['since']->format('d M Y') }}@endif</span>
          @else<span class="badge bg-slate-100 text-slate-600">{{ __('Not started') }}</span>@endif
        </div>
        <p class="text-sm mt-1">{{ __($s['does']) }}</p>
        <p class="text-sm mt-1 text-slate-600">🔗 {{ __($s['links']) }}</p>
        <ul class="mt-2 flex flex-wrap gap-2 text-xs">
          @foreach($s['checks'] as $c)
            <li class="rounded-full px-2.5 py-1 {{ $c['ok'] ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800' }}">{{ $c['ok'] ? '✓' : '!' }} {{ __($c['label']) }}: <b>{{ $c['value'] }}</b>
              @if($c['route'])<a href="{{ \App\Support\Menu::url($c['route']) }}" class="underline ml-1">{{ __('open') }}</a>@endif</li>
          @endforeach
        </ul>
      </div>
      <div class="shrink-0">
        @if($s['running'])
          <form method="post" action="{{ route('super.plan.stop', $s['key']) }}" onsubmit="return confirm('{{ __('Pause this part? It disappears for everyone; its data is kept.') }}')">@csrf<button class="btn btn-light">{{ __('Pause') }}</button></form>
        @elseif($s['blocked'])
          <div class="text-xs text-slate-500 max-w-[180px]">{{ __('Start first') }}: {{ collect($s['blocked'])->map(fn ($n) => __($n))->join(', ') }}</div>
        @else
          <form method="post" action="{{ route('super.plan.start', $s['key']) }}" onsubmit="return confirm('{{ __('Start this part today?') }}')">@csrf<button class="btn btn-primary">▶ {{ __('Start') }}</button></form>
        @endif
      </div>
    </div>

    @if($s['key'] === 'accounting' && $accounting)
    <form method="post" action="{{ route('super.plan.opening') }}" class="border-t p-4 bg-white">@csrf
      <div class="font-semibold mb-1">{{ __('Opening balances') }}</div>
      @if($opening)
        <div class="text-sm text-green-700 mb-2">✓ {{ __('Posted on') }} {{ $opening->date->format('d M Y') }} ({{ $opening->number }}). {{ __('Post again only for an account that was left out.') }}</div>
      @else
        <div class="text-sm text-slate-500 mb-2">{{ __('The money in each account on the start day. It is posted once against “Owner equity / opening balance”.') }}</div>
      @endif
      <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-2 mb-2">
        @foreach($moneyAccounts as $ma)
          <label class="text-sm"><span class="text-slate-600">{{ $ma->name }}@if($ma->location) · {{ $ma->location->name }}@endif</span>
            <input type="number" step="0.01" min="0" name="amounts[{{ $ma->id }}]" class="inp" placeholder="0"></label>
        @endforeach
      </div>
      <div class="flex flex-wrap items-end gap-3">
        <label class="text-sm flex items-center gap-2"><input type="checkbox" name="stock" value="1" @checked($stockValue > 0 && ! $opening)> {{ __('Add the stock on hand') }}: <b>{{ $U::tk($stockValue, 2) }}</b></label>
        <div><label class="lbl">{{ __('Date') }}</label><input type="date" name="date" value="{{ ($stages['accounting']['since'] ?? now())->toDateString() }}" class="inp"></div>
        <button class="btn btn-dark" onclick="return confirm('{{ __('Post these opening balances to the books?') }}')">{{ __('Post opening balances') }}</button>
      </div>
    </form>
    @endif
  </li>
@endforeach
</ol>
@endsection
