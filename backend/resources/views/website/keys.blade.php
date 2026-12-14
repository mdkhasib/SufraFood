@extends('layouts.app')
@section('title', __('Website keys'))
@section('content')
@if($k = session('new_key'))
<div class="card p-4 mb-4 border-2 border-amber-400">
  <b>{{ __('Copy this now — it is shown only once.') }}</b>
  <div class="mt-2 text-sm">{{ $k['name'] }}</div>
  <div class="mt-1">ERP_SITE_KEY=<code class="select-all break-all">{{ $k['key'] }}</code></div>
  @if($k['secret'])<div>ERP_REFRESH_SECRET=<code class="select-all break-all">{{ $k['secret'] }}</code></div>@endif
  <div class="text-xs text-slate-500 mt-2">{{ __('Put it in that website\'s server settings (.env). Never put it in a web page, an app or a shared document.') }}</div>
</div>
@endif
<div class="card p-4 mb-4">
  <form method="post" action="{{ route('super.keys.save') }}" class="flex flex-wrap items-end gap-3">
    @csrf
    <div><label class="lbl">{{ __('Website') }}</label><input name="name" class="inp !w-52" placeholder="Sufra Food website" required></div>
    <div><label class="lbl">{{ __('Refresh address (optional)') }}</label><input name="refresh_url" class="inp !w-80" placeholder="https://sufrafood.com/api/erp/refresh"></div>
    <label class="flex items-center gap-2 pb-2"><input type="checkbox" name="portal" value="1"> {{ __('Staff can sign in on this website') }}</label>
    <button class="btn btn-primary">{{ __('Make a key') }}</button>
  </form>
</div>
<div class="card overflow-x-auto">
<table class="t">
  <tr><th>{{ __('Website') }}</th><th>{{ __('Key starts with') }}</th><th>{{ __('Staff sign-in') }}</th><th>{{ __('Refresh address') }}</th><th>{{ __('Last used') }}</th><th>{{ __('On') }}</th><th></th></tr>
  @forelse($clients as $c)
  <tr>
    <td>{{ $c->name }}</td><td><code>{{ $c->key_start }}…</code></td><td>{{ $c->portal ? '✓' : '—' }}</td><td class="text-xs">{{ $c->refresh_url ?: '—' }}</td>
    <td>{{ $c->last_used_at?->diffForHumans() ?: __('never') }}</td><td>{{ $c->active ? '✓' : '—' }}</td>
    <td class="whitespace-nowrap text-right">
      <form method="post" action="{{ route('super.keys.update', $c) }}" class="inline" onsubmit="return confirm('{{ __('Sure?') }}')">@csrf<input type="hidden" name="action" value="rotate"><button class="btn btn-light btn-sm">{{ __('New key') }}</button></form>
      <form method="post" action="{{ route('super.keys.update', $c) }}" class="inline">@csrf<input type="hidden" name="action" value="toggle"><button class="btn btn-light btn-sm">{{ $c->active ? __('Switch off') : __('Switch on') }}</button></form>
    </td>
  </tr>
  @empty
  <tr><td colspan="7" class="text-slate-400 text-center">{{ __('No website has a key yet.') }}</td></tr>
  @endforelse
</table>
</div>
@endsection
