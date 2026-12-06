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
@if($u->is_super_admin && ! \App\Support\DemoDb::active())
<div class="card p-5 mt-4">
  <div class="flex flex-wrap items-end gap-3 mb-3">
    <div>
      <div class="font-semibold">🔁 {{ __('Switch to another account (testing)') }}</div>
      <div class="text-xs text-slate-500">{{ __('Open the system exactly as that person sees it, without their password. A bar at the top brings you back. Every switch is in the audit log.') }}</div>
    </div>
    @if(\App\Support\DemoDb::ready())
    <div class="flex rounded-lg border overflow-hidden text-sm font-semibold">
      <a href="{{ route('profile', ['db' => 'prod']) }}" class="px-3 py-1.5 {{ $switchDb === 'prod' ? 'bg-slate-900 text-white' : 'bg-white' }}">{{ __('Production') }}</a>
      <a href="{{ route('profile', ['db' => 'demo']) }}" class="px-3 py-1.5 {{ $switchDb === 'demo' ? 'bg-fuchsia-600 text-white' : 'bg-white' }}">🧪 {{ __('Demo database') }}</a>
    </div>
    @endif
    <form class="ml-auto flex gap-2"><input type="hidden" name="db" value="{{ $switchDb }}"><select name="role" class="inp !w-48" onchange="this.form.submit()"><option value="">{{ __('Any role') }}</option>@foreach($roles as $rl)<option value="{{ $rl->key }}" @selected(request('role') === $rl->key)>{{ $rl->name }}</option>@endforeach<option value="MEMBER" @selected(request('role') === 'MEMBER')>{{ __('Members / owners') }}</option></select><input name="q" value="{{ request('q') }}" class="inp !w-64" placeholder="{{ __('name, ID, role or branch…') }}"><button class="btn btn-light">{{ __('Search') }}</button></form>
  </div>
  <div class="overflow-x-auto max-h-[480px]"><table class="t">
    <tr><th>ID</th><th>{{ __('Name') }}</th><th>{{ __('Role') }}</th><th>{{ __('Location') }}</th><th></th></tr>
    @forelse($switch as $a)
      <tr>
        <td class="font-mono font-semibold whitespace-nowrap">{{ $a->employee_code }}</td>
        <td>{{ $a->name }} @if(isset(\App\Services\AccountSwitch::KEY[$a->employee_code]))<span class="ml-1 text-[11px] rounded bg-indigo-50 text-indigo-700 px-1.5 py-0.5">{{ \App\Services\AccountSwitch::KEY[$a->employee_code] }}</span>@endif</td>
        <td>{{ $a->role?->name }}</td><td>{{ $a->location?->name }}</td>
        <td class="text-right"><form method="post" action="{{ $switchDb === 'demo' ? route('super.switch.demo', $a->id) : route('super.switch', $a) }}">@csrf<button class="btn btn-primary btn-sm whitespace-nowrap">{{ __('Switch') }} →</button></form></td>
      </tr>
    @empty
      <tr><td colspan="5" class="text-slate-500">{{ __('No account found.') }}</td></tr>
    @endforelse
  </table></div>
</div>
@endif
@endsection
