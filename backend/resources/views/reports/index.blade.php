@extends('layouts.app')
@section('title', __('Reports'))
@section('content')
@foreach($tiles as $group => $list)
@php($part = $list[0][4])
@php($running = $parts[$part]['running'] ?? true)
@php($open = collect($list)->filter(fn ($t) => $t[3]))
@continue($open->isEmpty() && $running)
<section class="mb-5">
  <div class="flex items-baseline gap-3 mb-2">
    <h2 class="font-semibold text-lg">{{ __($group) }}</h2>
    @unless($running)<span class="text-xs text-amber-700">{{ __('Starts when this part is started') }}: {{ __($parts[$part]['name']) }}</span>@endunless
  </div>
  <div class="grid sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-3">
    @foreach($list as [$title, $what, $route, $can])
      @if($can)
        <a href="{{ \App\Support\Menu::url($route) }}" class="card p-4 hover:ring-2 hover:ring-brand-500 transition block">
          <div class="font-semibold text-brand-800">{{ __($title) }} →</div>
          <div class="text-sm text-slate-500 mt-1">{{ __($what) }}</div>
        </a>
      @elseif(! $running)
        <div class="card p-4 opacity-60">
          <div class="font-semibold text-slate-500">{{ __($title) }}</div>
          <div class="text-sm text-slate-400 mt-1">{{ __($what) }}</div>
        </div>
      @endif
    @endforeach
  </div>
</section>
@endforeach
@endsection
