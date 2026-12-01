@extends('layouts.app')
@section('title', __('Face attendance'))
@section('content')
@if(! $on)<div class="card p-4 mb-4 bg-amber-50 border-amber-200 text-amber-900 text-sm">{{ __('Face attendance is OFF — Company settings → Attendance.') }}</div>@endif
<div class="card p-4 mb-4 text-sm text-slate-600">{{ __('Staff photos are taken in the mobile app (Me → Face photo, or the branch phone → Face attendance → Add photo). Approve clear front photos of the right person; then they can check in by looking at the branch phone. Every face check-in keeps a photo.') }}</div>
<div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-3">
  @foreach($people as $p)
    <div class="card p-3 flex gap-3 {{ $p->face_status === 'PENDING' ? 'ring-2 ring-amber-400' : '' }}">
      <div class="h-20 w-20 shrink-0 rounded-lg bg-slate-100 overflow-hidden grid place-items-center">@if($p->photo)<img src="{{ \App\Support\Brand::fileUrl($p->photo) }}" class="h-full w-full object-cover" alt="">@else<span class="text-2xl">🙂</span>@endif</div>
      <div class="min-w-0 flex-1 text-sm">
        <div class="font-semibold truncate">{{ $p->name }}</div>
        <div class="text-xs text-slate-500 truncate">{{ $p->employee_code }} · {{ $p->role?->name }}</div>
        <div class="text-xs text-slate-500">{{ $p->location?->name }} · {{ ['GPS' => 'GPS only', 'FACE' => 'Face only', 'BOTH' => 'GPS or face'][\App\Support\AttendanceRules::method($p)] }}</div>
        <div class="mt-1">{!! \App\Support\Ui::badge($p->face_status) !!}</div>
        @if($p->face_status === 'PENDING')
          <form method="post" action="{{ route('faces.verify', $p) }}" class="flex gap-1 mt-1">@csrf
            <button name="decision" value="approve" class="btn btn-green btn-sm">✓</button><button name="decision" value="reject" class="btn btn-light btn-sm text-red-600">✕</button></form>
        @endif
      </div>
    </div>
  @endforeach
</div>
@endsection
