@extends('layouts.app')
@section('title', __('App errors'))
@section('content')
<div class="card p-3 mb-3 text-sm text-slate-600">{{ __('Errors the Android app met on people’s phones (camera, face scan, scanner …). Newest first. Send a screenshot of an entry to the developer when something does not work.') }}</div>
<div class="card overflow-x-auto"><table class="t text-sm">
  <tr><th>{{ __('When') }}</th><th>{{ __('Who') }}</th><th>{{ __('Where') }}</th><th>{{ __('Phone / app') }}</th><th>{{ __('Error') }}</th></tr>
  @forelse($errors_ as $e)
    <tr class="align-top"><td class="whitespace-nowrap">{{ $e->created_at->format('d M h:i A') }}</td><td>{{ $e->user?->name ?? '—' }}</td><td class="font-mono text-xs">{{ $e->where }}</td>
      <td class="text-xs">{{ $e->device }}<br>{{ $e->app_version }}</td><td><pre class="whitespace-pre-wrap text-xs max-w-[640px]">{{ \Illuminate\Support\Str::limit($e->message, 1500) }}</pre></td></tr>
  @empty
    <tr><td colspan="5" class="text-slate-500">{{ __('No errors reported.') }}</td></tr>
  @endforelse
</table></div>
<div class="mt-3">{{ $errors_->links() }}</div>
@endsection
