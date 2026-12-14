@extends('layouts.app')
@section('title', __('Profile change requests'))
@section('content')
<div class="card overflow-x-auto">
<table class="t">
  <tr><th>{{ __('Person') }}</th><th>{{ __('Asks for') }}</th><th>{{ __('New value') }}</th><th>{{ __('When') }}</th><th>{{ __('Status') }}</th><th></th></tr>
  @forelse($list as $q)
  <tr>
    <td>{{ $q->user->name }}<div class="text-xs text-slate-400">{{ $q->user->employee_code }}</div></td>
    <td>@if($q->kind==='REPRINT'){{ __('New print') }} · {{ __(\App\Models\IdCard::TYPES[$q->card?->type] ?? 'Card') }}@else{{ __(\App\Models\ProfileChangeRequest::FIELDS[$q->field] ?? $q->field) }}@endif</td>
    <td>@if($q->field==='portrait' && $q->file)<a href="{{ route('cards.requests.photo', $q) }}" target="_blank"><img src="{{ route('cards.requests.photo', $q) }}" class="h-16 w-16 rounded-lg object-cover border" alt=""></a>@else{{ $q->value }}@endif
      @if($q->request_note)<div class="text-xs text-slate-500">{{ $q->request_note }}</div>@endif</td>
    <td class="whitespace-nowrap">{{ $q->created_at->format('d M, h:i A') }}</td>
    <td>{!! \App\Support\Ui::badge($q->status) !!}@if($q->note)<div class="text-xs text-slate-500">{{ $q->note }}</div>@endif</td>
    <td>@if($q->status==='PENDING')
      <form method="post" action="{{ route('cards.requests.decide', $q) }}" class="flex gap-1">@csrf
        <input name="note" class="inp !w-40 !py-1" placeholder="{{ __('Note (optional)') }}">
        <button name="decision" value="approve" class="btn btn-primary btn-sm">{{ __('Approve') }}</button>
        <button name="decision" value="reject" class="btn btn-light btn-sm text-red-600">{{ __('Reject') }}</button>
      </form>@endif</td>
  </tr>
  @empty
  <tr><td colspan="6" class="text-slate-400 text-center">{{ __('Nothing yet.') }}</td></tr>
  @endforelse
</table>
</div>
<div class="mt-3">{{ $list->links() }}</div>
@endsection
