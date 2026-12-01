@extends('layouts.app')
@section('title', __('My profile'))
@section('content')
<div class="grid md:grid-cols-2 gap-4">
  <div class="card p-5 text-sm space-y-1.5">
    <div class="text-lg font-bold">{{ $u->name }} <span class="text-slate-400 font-normal">{{ $u->name_bn }}</span></div>
    <div>ID: <b>{{ $u->employee_code }}</b> · Phone: {{ $u->phone }}</div>
    <div>{{ $u->position }} · {{ $u->is_super_admin ? 'Super Admin' : $u->role?->name }} {{ $u->is_company_admin ? '· Company Admin' : '' }}</div>
    <div>{{ $u->location?->name }} · {{ $u->department?->name }} · reports to {{ $u->manager?->name ?? '—' }}</div>
    <div class="pt-2 text-xs text-slate-500">Permissions: {{ count($u->effectivePermissions()) }} · Features on for me: {{ count($u->enabledFeatures()) }}</div>
  </div>
  <form method="post" action="{{ route('profile.password') }}" class="card p-5 space-y-3">@csrf
    <div class="font-semibold">{{ __('Change password') }}</div>
    <div><label class="lbl">Current</label><input type="password" name="current" class="inp" required></div>
    <div><label class="lbl">New</label><input type="password" name="password" class="inp" required></div>
    <div><label class="lbl">Repeat new</label><input type="password" name="password_confirmation" class="inp" required></div>
    <button class="btn btn-primary">{{ __('Save') }}</button>
  </form>
  <form method="post" action="{{ route('profile.payout') }}" class="card p-5 space-y-3">@csrf
    <div class="font-semibold">💸 {{ __('Where my wallet money is sent') }}</div>
    <div class="text-xs text-slate-500">{{ __('Profit share collects in your wallet. When you withdraw, accounts sends it here.') }} <a href="{{ route('wallet') }}" class="text-brand-700 font-semibold">{{ __('Open my wallet') }} (৳{{ number_format(\App\Services\WalletService::balance($u), 2) }})</a></div>
    <div><label class="lbl">bKash</label><input name="payout_bkash" value="{{ old('payout_bkash', $u->payout_bkash) }}" class="inp" inputmode="tel" placeholder="01XXXXXXXXX"></div>
    <div><label class="lbl">Nagad</label><input name="payout_nagad" value="{{ old('payout_nagad', $u->payout_nagad) }}" class="inp" inputmode="tel" placeholder="01XXXXXXXXX"></div>
    <div><label class="lbl">{{ __('Bank account (bank, branch, account number)') }}</label><input name="payout_bank" value="{{ old('payout_bank', $u->payout_bank) }}" class="inp"></div>
    <button class="btn btn-primary">{{ __('Save') }}</button>
  </form>
  <div class="card p-5 text-sm space-y-2">
    <div class="font-semibold">🙂 {{ __('Face attendance photo') }}</div>
    @if($u->photo)<img src="{{ \App\Support\Brand::fileUrl($u->photo) }}" class="h-32 w-32 object-cover rounded-xl border" alt="">@endif
    <div>{{ __('Status') }}: {!! \App\Support\Ui::badge($u->face_status) !!}</div>
    <div class="text-xs text-slate-500">{{ __('Your photo is taken in the mobile app (Me → Face photo) or by the branch manager, and the manager checks it. After that your face can be scanned for attendance on the branch phone.') }}</div>
  </div>
</div>
@endsection
