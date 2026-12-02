@extends('layouts.app')
@section('title', __('Demo & production'))
@section('content')
<div class="grid lg:grid-cols-2 gap-4">
  <div class="card p-5 space-y-3">
    <div class="text-lg font-bold">🧪 {{ __('Demo database') }}</div>
    <p class="text-sm text-slate-600">{{ __('A separate database filled with demo branches, staff, orders and stock. Whatever people do in demo mode is saved there — the real (production) data is never touched.') }}</p>
    <table class="t text-sm">
      <tr><td class="text-slate-500">{{ __('Status') }}</td><td>@if($st['ready'])<span class="badge bg-green-100 text-green-800">{{ __('Ready') }}</span>@elseif(!$st['supported'])<span class="badge bg-red-100 text-red-800">{{ __('Not possible on this server') }}</span>@else<span class="badge bg-slate-100 text-slate-700">{{ __('Not built yet') }}</span>@endif</td></tr>
      <tr><td class="text-slate-500">{{ __('Where') }}</td><td class="font-mono text-xs">{{ $st['driver'] }} · {{ $st['where'] }} @if($st['size_mb'])· {{ $st['size_mb'] }} MB @endif</td></tr>
      @if($st['ready'])<tr><td class="text-slate-500">{{ __('Inside') }}</td><td>{{ $st['users'] }} {{ __('people') }} · {{ $st['orders'] }} {{ __('POS orders') }}</td></tr>@endif
      @if($st['built'])<tr><td class="text-slate-500">{{ __('Built') }}</td><td>{{ $st['built'] }}</td></tr>@endif
    </table>
    @if($st['supported'])
    <form method="post" action="{{ route('super.demodb.build') }}" onsubmit="if(!confirm(@js(__('Build the demo database again? Everything done in demo mode so far is erased and fresh demo data is loaded. Production data is not touched.')))) return false; this.querySelector('button').disabled=true; this.querySelector('button').innerText=@js(__('Building… (about a minute)'));">@csrf
      <button class="btn btn-primary">{{ $st['ready'] ? '♻ '.__('Reset demo data') : '⚙ '.__('Build the demo database') }}</button>
    </form>
    @else
    <div class="text-sm text-red-700">{{ __('The PHP SQLite extension is missing. Put DEMO_DB_CONNECTION=mysql and DEMO_DB_DATABASE / DEMO_DB_USERNAME / DEMO_DB_PASSWORD of a second MySQL database in the server settings.') }}</div>
    @endif
  </div>

  <form method="post" action="{{ route('super.demodb.save') }}" class="card p-5 space-y-3">@csrf
    <div class="text-lg font-bold">🔀 {{ __('Demo mode') }}</div>
    <label class="flex items-center gap-3 rounded-lg border p-3 {{ $st['mode'] ? 'bg-amber-50 border-amber-300' : '' }}">
      <input type="checkbox" name="demo_mode" value="1" @checked($st['mode']) @disabled(!$st['ready']) class="w-5 h-5">
      <span><b>{{ __('Demo mode ON') }}</b><br><span class="text-xs text-slate-500">{{ __('Demo accounts can sign in (web and app) and work in the demo database. The login screen shows a “Demo” tick. Production users keep working in production.') }}</span></span>
    </label>
    <div>
      <div class="font-semibold text-sm mb-1">{{ __('Send these roles to the demo database') }}</div>
      <div class="text-xs text-slate-500 mb-2">{{ __('While demo mode is on, people of these roles sign in with their own ID and password but land in the demo database, as the demo person with the same ID (or the same role) — handy for training a new cashier or manager.') }}</div>
      <div class="grid sm:grid-cols-2 gap-1 max-h-72 overflow-y-auto">
        @foreach($roles as $r)
          <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="roles[]" value="{{ $r->key }}" @checked(in_array($r->key, $forced))> {{ $r->name }}</label>
        @endforeach
      </div>
    </div>
    <button class="btn btn-dark">{{ __('Save') }}</button>
    <div class="text-xs text-slate-500 border-t pt-2">{{ __('The Super Admin can always test a demo account: My profile → Switch to another account → “Demo database”.') }}</div>
  </form>
</div>
@endsection
