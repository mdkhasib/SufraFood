@extends('layouts.app')
@section('title', __('Recurring checklists'))
@section('content')
@php($modes = ['PERSON' => 'One person', 'TEAM_ALL' => 'A team — everyone on shift', 'TEAM_ONE' => 'A team — one person (lead first)', 'ROLE' => 'Everyone with a role', 'TEAM_LEAD' => 'Team of a lead (old style)'])
<div class="card overflow-x-auto mb-5"><table class="t text-sm">
<tr><th>{{ __('Checklist') }}</th><th>{{ __('Where') }}</th><th>{{ __('Who') }}</th><th>{{ __('When') }}</th><th>{{ __('Proof') }}</th><th>{{ __('Active') }}</th></tr>
@forelse($items as $t)
@php($mode = $t->assign_mode ?: ($t->assignee_id ? 'PERSON' : 'TEAM_LEAD'))
<tr class="{{ $t->active ? '' : 'opacity-50' }}"><td class="font-medium">{{ $t->title }}<div class="text-xs text-slate-400">{{ $t->title_bn }}</div></td>
<td>{{ $t->scope === 'ALL_BRANCHES' ? __('Every branch') : $t->location?->name }}</td>
<td>{{ match($mode) { 'PERSON' => $t->assignee?->name, 'ROLE' => __('Every').' '.($roles[$t->role_key] ?? $t->role_key), 'TEAM_ALL' => __('Team').' '.$t->team?->name.' · '.__('all on shift'), 'TEAM_ONE' => __('Team').' '.$t->team?->name.' · '.__('one person'), default => __('On-shift team of').' '.$t->teamLead?->name } }}</td>
<td>{{ $t->whenLabel() }}</td><td>{{ $t->proof_required ? '📷' : '' }}</td>
<td><form method="post" action="{{ route('tasks.templates.toggle', $t) }}">@csrf<button class="btn btn-light btn-sm">{{ $t->active ? '✓ on' : 'off' }}</button></form></td></tr>
@empty <tr><td colspan="6" class="text-center text-slate-400 py-6">{{ __('No checklists yet') }}</td></tr> @endforelse
</table></div>
<form method="post" action="{{ route('tasks.templates.save') }}" class="card p-5 grid sm:grid-cols-3 gap-3" x-data="{rec:'DAILY', mode:'TEAM_ALL', scope:'LOCATION'}">@csrf
  <div class="sm:col-span-3 font-semibold">+ {{ __('New recurring checklist') }}</div>
  <div><label class="lbl">{{ __('Title') }}</label><input name="title" class="inp" required placeholder="{{ __('e.g. Kitchen cleaning') }}"></div>
  <div><label class="lbl">{{ __('Title (বাংলা)') }}</label><input name="title_bn" class="inp"></div>
  <div><label class="lbl">{{ __('Description') }}</label><input name="description" class="inp" placeholder="{{ __('what to check / do') }}"></div>

  <div><label class="lbl">{{ __('Who does it') }}</label><select name="assign_mode" class="inp" x-model="mode">@foreach($modes as $k => $v)@continue($k === 'TEAM_LEAD')<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select></div>
  <div x-show="mode==='PERSON'"><label class="lbl">{{ __('Person') }}</label><select name="assignee_id" class="inp"><option value="">—</option>@foreach($people as $p)<option value="{{ $p->id }}">{{ $p->name }} · {{ $p->location?->name }}</option>@endforeach</select></div>
  <div x-show="mode==='TEAM_ALL' || mode==='TEAM_ONE'"><label class="lbl">{{ __('Team') }}</label><select name="team_id" class="inp"><option value="">—</option>@foreach($teams as $tm)<option value="{{ $tm->id }}">{{ $tm->name }} · {{ $tm->location?->name }}</option>@endforeach</select></div>
  <div x-show="mode==='ROLE'"><label class="lbl">{{ __('Role') }}</label><select name="role_key" class="inp">@foreach($roles as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
  <div x-show="mode==='ROLE'">
    @if($canAllBranches)
    <label class="lbl">{{ __('Where') }}</label><select name="scope" class="inp" x-model="scope"><option value="LOCATION">{{ __('One location') }}</option><option value="ALL_BRANCHES">{{ __('Every branch') }}</option></select>
    @endif
  </div>
  <div x-show="scope!=='ALL_BRANCHES' || mode!=='ROLE'"><label class="lbl">{{ __('Location') }}</label><select name="location_id" class="inp">@foreach($locations as $id=>$n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div>

  <div><label class="lbl">{{ __('Repeat') }}</label><select name="recurrence" class="inp" x-model="rec"><option value="DAILY">{{ __('Every day') }}</option><option value="WEEKLY">{{ __('On weekdays') }}</option><option value="MONTHLY">{{ __('Every N months') }}</option></select></div>
  <div x-show="rec==='WEEKLY'" class="sm:col-span-2 flex flex-wrap gap-3 text-sm items-end">@foreach(['Sun','Mon','Tue','Wed','Thu','Fri','Sat'] as $i=>$d)<label><input type="checkbox" name="weekdays[]" value="{{ $i }}"> {{ $d }}</label>@endforeach</div>
  <div x-show="rec==='MONTHLY'"><label class="lbl">{{ __('Every … months') }}</label><select name="every_months" class="inp">@foreach([1 => 'Every month', 2 => 'Every 2 months', 3 => 'Every 3 months', 6 => 'Every 6 months', 12 => 'Every year'] as $k => $v)<option value="{{ $k }}" @selected($k === 3)>{{ __($v) }}</option>@endforeach</select></div>
  <div x-show="rec==='MONTHLY'"><label class="lbl">{{ __('On day of month') }}</label><input type="number" name="day_of_month" min="1" max="31" value="1" class="inp"></div>
  <div><label class="lbl">{{ __('Starting') }}</label><input type="date" name="start_date" value="{{ today()->toDateString() }}" class="inp"></div>
  <div><label class="lbl">{{ __('Due time') }}</label><input type="time" name="due_time" class="inp" value="09:00" required></div>
  <div><label class="lbl">{{ __('Also at (same day, optional)') }}</label><input type="time" name="due_time2" class="inp"> <input type="time" name="due_time3" class="inp mt-1"></div>
  <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="proof_required" value="1"> {{ __('Photo proof') }}</label>
  <div class="sm:col-span-3 text-xs text-slate-500">{{ __('Examples: “Kitchen cleaning” → Kitchen team, everyone on shift, every day at 10:00 and 22:00. “Check fire extinguisher” → every Branch Manager at every branch, every 3 months on day 1.') }}</div>
  <div class="sm:col-span-3"><button class="btn btn-primary">{{ __('Save') }}</button></div>
</form>
@endsection
