@extends('layouts.app')
@section('title', __('ID & visiting cards'))
@section('content')
<div class="flex flex-wrap items-center gap-2 mb-4">
  <form class="flex flex-wrap gap-2">
    <input name="q" value="{{ request('q') }}" class="inp !w-56" placeholder="{{ __('Search') }}…">
    <select name="location_id" class="inp !w-48" onchange="this.form.submit()"><option value="">{{ __('Location') }}: all</option>
      @foreach($locations as $k=>$v)<option value="{{ $k }}" @selected(request('location_id')==$k)>{{ $v }}</option>@endforeach</select>
    <button class="btn btn-light">{{ __('Filter') }}</button>
  </form>
  <a href="{{ route('cards.requests') }}" class="btn btn-light ml-auto">{{ __('Change requests') }}@if($waiting) <span class="badge bg-red-600 text-white">{{ $waiting }}</span>@endif</a>
</div>
<form method="post" action="{{ route('cards.bulk') }}" x-data>
  @csrf
  <div class="card p-3 mb-3 flex flex-wrap items-center gap-2">
    <span class="text-sm text-slate-500">{{ __('With the ticked people:') }}</span>
    <select name="type" class="inp !w-48">@foreach(\App\Models\IdCard::TYPES as $k=>$v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select>
    <button name="action" value="issue" class="btn btn-primary" onclick="return confirm('{{ __('Issue a new card to everyone ticked? Their old card of this type stops working.') }}')">{{ __('Issue cards') }}</button>
    <button name="action" value="print" class="btn btn-light">{{ __('Print (PDF)') }}</button>
    <span class="text-xs text-slate-400">{{ __('Each page of the PDF is one side, at the real card size.') }}</span>
  </div>
  <div class="card overflow-x-auto">
  <table class="t">
    <tr><th><input type="checkbox" onclick="this.closest('table').querySelectorAll('[name=\'users[]\']').forEach(c=>c.checked=this.checked)"></th><th>ID</th><th>{{ __('Name') }}</th><th>{{ __('Title') }}</th><th>{{ __('Location') }}</th><th>{{ __('Active cards') }}</th><th>{{ __('Photo') }}</th><th></th></tr>
    @foreach($people as $u)
    <tr>
      <td><input type="checkbox" name="users[]" value="{{ $u->id }}"></td>
      <td>{{ $u->employee_code }}</td>
      <td>{{ $u->name }}</td>
      <td>{{ $u->position ?: $u->role?->name }}</td>
      <td>{{ $u->location?->name }}</td>
      <td>@forelse($u->cards as $c)<span class="badge {{ $c->state()==='ACTIVE' ? 'bg-emerald-100 text-emerald-800' : 'bg-amber-100 text-amber-800' }}">{{ __(\App\Models\IdCard::TYPES[$c->type]) }}{{ $c->state()==='EXPIRED' ? ' · expired' : '' }}</span> @empty <span class="text-slate-300">—</span>@endforelse</td>
      <td>{{ $u->profile?->portrait ? '✓' : '—' }}</td>
      <td class="text-right"><a href="{{ route('people.web', $u) }}" class="btn btn-light btn-sm">{{ __('Open') }}</a></td>
    </tr>
    @endforeach
  </table>
  </div>
</form>
<div class="mt-3">{{ $people->links() }}</div>
@endsection
