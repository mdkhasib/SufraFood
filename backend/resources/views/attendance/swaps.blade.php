@extends('layouts.app')
@section('title', __('Shift swaps'))
@section('content')
@php($U = \App\Support\Ui::class)
@php($label = fn($s) => $s->date->format('D d M'))
<div class="grid lg:grid-cols-3 gap-4">
  <div class="lg:col-span-2 space-y-4">
    @if($toDecide->count())
      <div class="card overflow-hidden border-amber-300">
        <div class="px-4 py-2.5 font-semibold border-b bg-amber-50">{{ __('To approve') }} ({{ $toDecide->count() }})</div>
        @foreach($toDecide as $s)
          <form method="post" class="px-4 py-3 border-b last:border-0 flex flex-wrap items-center gap-2">@csrf
            <div class="flex-1 text-sm"><b>{{ $s->requester->name }}</b> ↔ <b>{{ $s->target->name }}</b> · {{ $label($s) }}@if($s->reason)<div class="text-xs text-slate-500">“{{ $s->reason }}”</div>@endif</div>
            <input name="note" class="inp !w-40" placeholder="{{ __('note') }}">
            <button formaction="{{ route('swaps.act', [$s, 'approve']) }}" class="btn btn-green btn-sm">✓ {{ __('Approve & switch') }}</button>
            <button formaction="{{ route('swaps.act', [$s, 'reject']) }}" class="btn btn-red btn-sm">✕</button>
          </form>
        @endforeach
      </div>
    @endif
    <div class="card overflow-hidden">
      <div class="px-4 py-2.5 font-semibold border-b">{{ __('My swaps') }}</div>
      @forelse($mine as $s)
        @php($me = auth()->id())
        <div class="px-4 py-3 border-b last:border-0 flex flex-wrap items-center gap-2 text-sm">
          <div class="flex-1">{{ $s->requester_id === $me ? __('I asked').' '.$s->target->name : $s->requester->name.' '.__('asked me') }} · <b>{{ $label($s) }}</b>
            @if($s->reason)<span class="text-xs text-slate-500">· “{{ $s->reason }}”</span>@endif
            @if($s->decider)<div class="text-xs text-slate-500">{{ $s->decider->name }} {{ $s->decided_at?->format('d M h:i A') }} {{ $s->decision_note }}</div>@endif</div>
          {!! $U::badge($s->status) !!}
          @if($s->status === 'PENDING_TARGET' && $s->target_id === $me)
            <form method="post" action="{{ route('swaps.act', [$s, 'accept']) }}">@csrf<button class="btn btn-green btn-sm">✓ {{ __('Agree') }}</button></form>
            <form method="post" action="{{ route('swaps.act', [$s, 'decline']) }}">@csrf<button class="btn btn-light btn-sm">{{ __('No') }}</button></form>
          @endif
          @if(in_array($s->status, ['PENDING_TARGET', 'PENDING_MANAGER']) && $s->requester_id === $me)
            <form method="post" action="{{ route('swaps.act', [$s, 'cancel']) }}">@csrf<button class="btn btn-light btn-sm">✕</button></form>
          @endif
        </div>
      @empty <div class="px-4 py-6 text-center text-slate-400 text-sm">{{ __('No swaps yet') }}</div> @endforelse
    </div>
    @if($recent->count())
      <div class="card overflow-hidden"><div class="px-4 py-2.5 font-semibold border-b">{{ __('Recent at my branch') }}</div>
        @foreach($recent as $s)<div class="px-4 py-2 border-b last:border-0 text-sm flex gap-2"><span class="flex-1">{{ $s->requester->name }} ↔ {{ $s->target->name }} · {{ $label($s) }}</span>{!! $U::badge($s->status) !!}</div>@endforeach
      </div>
    @endif
  </div>
  @if(auth()->user()->hasPerm('shifts.swap'))
  <form method="post" action="{{ route('swaps.store') }}" class="card p-4 space-y-3 self-start" x-data="{d:'', theirs:@json($theirs)}">@csrf
    <div class="font-semibold">🔁 {{ __('Ask to switch a shift') }}</div>
    <div><label class="lbl">{{ __('Day') }}</label><select name="date" class="inp" x-model="d" required><option value="">—</option>
      @foreach($myRoster as $ro)<option value="{{ $ro->date->toDateString() }}">{{ $ro->date->format('D d M') }} · {{ __('mine') }}: {{ \App\Services\ShiftSwapService::label($ro) }}</option>@endforeach</select></div>
    <div><label class="lbl">{{ __('With') }}</label><select name="target_id" class="inp" required>
      @foreach($colleagues as $c)<option value="{{ $c->id }}" x-text="'{{ addslashes($c->name) }}'+(theirs[d] && theirs[d][{{ $c->id }}] ? ' · '+theirs[d][{{ $c->id }}] : (d ? ' · no roster' : ''))">{{ $c->name }}</option>@endforeach</select></div>
    <div><label class="lbl">{{ __('Why') }}</label><input name="reason" class="inp" placeholder="{{ __('e.g. family program') }}"></div>
    <button class="btn btn-primary w-full justify-center">{{ __('Send') }}</button>
    <div class="text-xs text-slate-500">{{ __('Your colleague agrees first, then the branch manager approves and the roster changes by itself.') }}</div>
    @if(! $myRoster->count())<div class="text-xs text-amber-700">{{ __('You have no roster for the next 3 weeks yet.') }}</div>@endif
  </form>
  @endif
</div>
@endsection
