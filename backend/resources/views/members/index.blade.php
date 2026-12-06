@extends('layouts.app')
@section('title', __('Members & owners'))
@section('content')
<div x-data="{sel:[]}">
<div class="flex flex-wrap gap-2 mb-4">
  @foreach($types as $k => $n)
    <a href="{{ route('members.index', ['type' => $k]) }}" class="card px-4 py-2 {{ request('type') === $k ? 'ring-2 ring-brand-500' : '' }}"><div class="text-xs text-slate-500">{{ $n }}</div><div class="text-xl font-bold">{{ $counts[$k] ?? 0 }}</div></a>
  @endforeach
  <a href="{{ route('members.index') }}" class="card px-4 py-2"><div class="text-xs text-slate-500">{{ __('All') }}</div><div class="text-xl font-bold">{{ $counts->sum() }}</div></a>
  <div class="ml-auto flex flex-wrap items-center gap-2">
    <a href="{{ route('members.rules') }}" class="btn btn-dark">% {{ __('Commission rates') }}</a>
    <a class="btn btn-light" target="_blank" :href="'{{ route('members.cards') }}?'+(sel.length ? sel.map(i=>'ids[]='+i).join('&') : 'type={{ request('type') }}')">🪪 <span x-text="sel.length ? '{{ __('Print cards') }} ('+sel.length+')' : '{{ __('Print all cards') }}'"></span></a>
  </div>
</div>

<div class="grid lg:grid-cols-2 gap-4 mb-4">
  <form method="post" action="{{ route('members.store') }}" class="card p-4 grid sm:grid-cols-2 gap-2">@csrf
    <div class="sm:col-span-2 font-semibold">+ {{ __('Add one') }}</div>
    <input name="name" class="inp" placeholder="{{ __('Name') }} *" required>
    <input name="mobile" class="inp" placeholder="{{ __('Mobile') }} * 01XXXXXXXXX" required>
    <input name="email" type="email" class="inp" placeholder="{{ __('Email (optional)') }}">
    <select name="type" class="inp">@foreach($types as $k => $n)<option value="{{ $k }}">{{ $n }}</option>@endforeach</select>
    <div class="sm:col-span-2 text-xs text-slate-500">{{ __('If the mobile number belongs to a staff member (e.g. the MD), they keep their job menus and also become this member type.') }}</div>
    <div><button class="btn btn-primary">{{ __('Save') }}</button></div>
  </form>
  <form method="post" action="{{ route('members.import') }}" enctype="multipart/form-data" class="card p-4 space-y-2">@csrf
    <div class="font-semibold">⬆ {{ __('Import from Excel') }}</div>
    <div class="text-xs text-slate-500">{{ __('Two columns are enough: name and mobile (a heading row is optional). Email and type columns are optional too; without a type the one chosen below is used. Excel .xlsx or .csv. A number already in the system is updated, not added twice.') }} <a href="{{ route('members.template') }}" class="text-brand-700 font-semibold">{{ __('Download a sample file') }}</a></div>
    <input type="file" name="file" accept=".xlsx,.csv" class="text-sm" required>
    <div class="flex gap-2 items-center"><span class="text-sm">{{ __('Type when the row has none') }}</span><select name="type" class="inp !w-48">@foreach($types as $k => $n)<option value="{{ $k }}">{{ $n }}</option>@endforeach</select></div>
    <button class="btn btn-dark">{{ __('Import') }}</button>
  </form>
</div>

<form class="card p-3 mb-3 flex gap-2"><input type="hidden" name="type" value="{{ request('type') }}"><input name="q" value="{{ request('q') }}" class="inp !w-64" placeholder="{{ __('name, mobile or ID…') }}"><button class="btn btn-light">{{ __('Search') }}</button></form>
<div class="card overflow-x-auto"><table class="t text-sm">
  <tr><th><input type="checkbox" @change="sel = $event.target.checked ? @js($list->pluck('id')) : []"></th><th>ID</th><th>{{ __('Name') }}</th><th>{{ __('Mobile') }}</th><th>{{ __('Type') }}</th><th>{{ __('Login') }}</th><th class="text-right">{{ __('Commission earned') }}</th><th class="text-right">{{ __('Wallet') }}</th><th></th></tr>
  @forelse($list as $m)
    <tr class="{{ $m->status !== 'ACTIVE' ? 'opacity-50' : '' }}">
      <td><input type="checkbox" :value="{{ $m->id }}" x-model.number="sel"></td>
      <td class="font-mono whitespace-nowrap">{{ $m->employee_code }}</td>
      <td>{{ $m->name }} @if($m->account_type === 'STAFF')<span class="badge bg-slate-100 text-slate-700">{{ __('staff') }}</span>@endif<div class="text-xs text-slate-500">{{ $m->email }}</div></td>
      <td class="font-mono">{{ $m->phone }}</td>
      <td><form method="post" action="{{ route('members.update', $m) }}">@csrf<input type="hidden" name="do" value="type"><select name="type" class="inp !py-0.5 !w-36" onchange="this.form.submit()">@foreach($types as $k => $n)<option value="{{ $k }}" @selected($m->member_type === $k)>{{ $n }}</option>@endforeach</select></form></td>
      <td class="text-xs">{{ $m->account_type === 'MEMBER' ? __('member menus only') : __('staff + member') }}</td>
      <td class="text-right">৳{{ number_format($earned[$m->id] ?? 0, 2) }}</td><td class="text-right font-semibold">৳{{ number_format($balance[$m->id] ?? 0, 2) }}</td>
      <td class="whitespace-nowrap text-right">
        @if($m->account_type === 'MEMBER')<form method="post" action="{{ route('members.update', $m) }}" class="inline" onsubmit="return confirm(@js(__('Reset the password to the first password?')))">@csrf<input type="hidden" name="do" value="password"><button class="btn btn-light btn-sm" title="{{ __('Reset password') }}">🔑</button></form>@endif
        <form method="post" action="{{ route('members.update', $m) }}" class="inline">@csrf<input type="hidden" name="do" value="remove"><button class="btn btn-light btn-sm">{{ $m->account_type === 'MEMBER' ? ($m->status === 'ACTIVE' ? __('Deactivate') : __('Activate')) : __('Not a member') }}</button></form>
      </td>
    </tr>
  @empty
    <tr><td colspan="9" class="text-slate-500">{{ __('No members yet. Add one or import an Excel file.') }}</td></tr>
  @endforelse
</table></div>
<div class="mt-3">{{ $list->links() }}</div>
</div>
@endsection
