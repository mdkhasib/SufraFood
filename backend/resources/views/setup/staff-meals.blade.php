@extends('layouts.app')
@section('title', __('Staff meal allowance'))
@section('content')
<form method="post" action="{{ route('setup.staff_meals.save') }}" class="max-w-2xl space-y-4">@csrf
  <div class="card p-4">
    <label class="lbl">{{ __('Allowance per person per day ৳ (breakfast, lunch and dinner together)') }}</label>
    <input name="default" type="number" min="0" step="any" value="{{ old('default', $default) }}" class="inp !w-40" required>
    <div class="text-xs text-slate-500 mt-1">{{ __('It starts again every day. Unused money is not carried forward and is not paid out.') }}</div>
  </div>
  <div class="card overflow-x-auto">
    <table class="t">
      <tr><th>{{ __('Role') }}</th><th>{{ __('People') }}</th><th>{{ __('Own allowance ৳ (blank = company figure, 0 = none)') }}</th></tr>
      @foreach($roles as $role)
        <tr><td>{{ $role->name }}</td><td>{{ $role->users_count }}</td>
          <td><input name="role[{{ $role->id }}]" type="number" min="0" step="any" class="inp !w-32 !py-1" placeholder="{{ (float) $default }}" value="{{ old('role.'.$role->id, $role->meal_allowance === null ? '' : (float) $role->meal_allowance) }}"></td></tr>
      @endforeach
    </table>
  </div>
  <button class="btn btn-primary">{{ __('Save') }}</button>
</form>
@endsection
