@extends('layouts.app')
@section('title', __('Company settings'))
@section('content')
@php($super = auth()->user()->is_super_admin)
<div x-data="{tab: '{{ session('settings_tab') ?: \Illuminate\Support\Str::slug(array_key_first($sections)) }}'}" class="grid lg:grid-cols-[220px_1fr] gap-4">
  <nav class="card p-2 self-start text-sm">
    @foreach($sections as $title => $rows)
      @php($slug = \Illuminate\Support\Str::slug($title))
      <button type="button" class="w-full text-left rounded-lg px-3 py-2" :class="tab==='{{ $slug }}' ? 'bg-brand-50 text-brand-800 font-semibold' : 'hover:bg-slate-50'" @click="tab='{{ $slug }}'">{{ __($title) }}</button>
    @endforeach
    <div class="text-[11px] text-slate-400 px-3 pt-2 border-t mt-2">{{ $super ? __('Company Admins can use this page only if you allow it under Modules & features.') : __('The Super Admin lets Company Admins manage these settings.') }}</div>
  </nav>
  <form method="post" action="{{ route('setup.settings.save') }}" enctype="multipart/form-data" class="card p-5">@csrf
    {{-- Enter in any field means Save, never one of the buttons further down --}}
    <button style="position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%)" tabindex="-1" aria-hidden="true">{{ __('Save settings') }}</button>
    @foreach($sections as $title => $rows)
      <div x-show="tab==='{{ \Illuminate\Support\Str::slug($title) }}'" @if(!$loop->first) x-cloak @endif>
        <div class="font-semibold text-lg mb-3">{{ __($title) }}</div>
        <div class="grid sm:grid-cols-2 gap-4">
        @foreach($rows as $k => $def)
          @continue(($def[2] ?? null)==='super' && !$super)
          @php($name = str_replace('.', '__', $k))
          @php($val = \App\Support\Features::setting($k))
          <div class="{{ ($def[2] ?? null)==='super' ? 'sm:col-span-2 rounded-lg bg-amber-50 border border-amber-200 p-3' : ($def[1]==='image' ? 'sm:col-span-2' : '') }}">
            <label class="lbl">{{ __($def[0]) }}</label>
            @if($def[1]==='bool')
              <input type="hidden" name="{{ $name }}__present" value="1">
              <label class="flex items-center gap-2"><input type="checkbox" name="{{ $name }}" value="1" @checked((int)$val)> {{ __('Enabled') }}</label>
            @elseif($def[1]==='image')
              @php($logo = $k === 'company.logo' ? \App\Support\Brand::logoUrl() : \App\Support\Brand::fileUrl($val))
              <div class="flex items-center gap-3">
                <div class="h-16 w-16 shrink-0 rounded-xl border bg-slate-50 grid place-items-center overflow-hidden">@if($logo)<img src="{{ $logo }}" class="max-h-16 max-w-16 object-contain">@else<span class="text-slate-300 text-xs">none</span>@endif</div>
                <div class="text-xs space-y-1"><input type="file" name="{{ $name }}" accept="image/png,image/jpeg,image/webp" class="text-sm">
                  <div class="text-slate-400">{{ $k === 'company.logo' ? __('The Sufra Food logo is used unless you upload another (max 2 MB). Bills print it in black & white.') : __('PNG / JPG, max 2 MB.') }}</div>
                  @if($logo && ($k !== 'company.logo' || \App\Support\Brand::logoPath()))<label class="flex items-center gap-1 text-red-600"><input type="checkbox" name="{{ $name }}__remove" value="1"> {{ __('Remove') }}</label>@endif</div>
              </div>
            @elseif($def[1]==='select')
              <select name="{{ $name }}" class="inp">@foreach($def[2] as $o=>$l)<option value="{{ $o }}" @selected($val==$o)>{{ __($l) }}</option>@endforeach</select>
            @else
              <input type="{{ $def[1]==='time' ? 'time' : ($def[1]==='number' ? 'number' : 'text') }}" step="any" name="{{ $name }}" value="{{ $val }}" class="inp">
            @endif
          </div>
        @endforeach
        @if($title === 'Backup server')@include('setup._backup')@endif
        </div>
        @if($title === 'Logo & bill (POS)')
          <div class="mt-5 border-t pt-4">
            <div class="font-semibold">{{ __('Bill logo, branch by branch') }}</div>
            <div class="text-xs text-slate-500 mb-2">{{ __('A branch with its own logo prints it on its POS bills. The others print the company logo above. Choose the file, then press Save.') }}</div>
            <div class="space-y-2">
              @foreach(\App\Models\Location::where('type', 'BRANCH')->orderBy('name')->get() as $b)
                @php($own = \App\Support\Brand::branchLogoPath($b))
                <div class="flex flex-wrap items-center gap-3 rounded-lg border p-2">
                  <div class="h-12 w-24 shrink-0 rounded-lg border bg-slate-50 grid place-items-center overflow-hidden">@if($own)<img src="{{ \App\Support\Brand::fileUrl($own) }}" class="max-h-12 max-w-24 object-contain" alt="">@else<span class="text-[10px] text-slate-400">{{ __('company logo') }}</span>@endif</div>
                  <div class="min-w-0 flex-1">
                    <div class="text-sm font-semibold">{{ $b->name }}</div>
                    <input type="file" name="branch_logo[{{ $b->id }}]" accept="image/png,image/jpeg,image/webp" class="text-xs max-w-full">
                    @if($own)<label class="flex items-center gap-1 text-xs text-red-600"><input type="checkbox" name="branch_logo_remove[{{ $b->id }}]" value="1"> {{ __('Remove') }}</label>@endif
                  </div>
                  <a href="{{ route('setup.bill.preview', ['branch' => $b->id]) }}" target="_blank" class="btn btn-light btn-sm">🧾 {{ __('See bill') }}</a>
                </div>
              @endforeach
            </div>
          </div>
          <div class="mt-5 border-t pt-4">
            <div class="flex items-center gap-2 mb-2"><div class="font-semibold">{{ __('Bill preview') }}</div><span class="text-xs text-slate-500">{{ __('Save to update. Uses the latest paid bill, or a sample.') }}</span>
              <a href="{{ route('setup.bill.preview') }}" target="_blank" class="btn btn-light btn-sm ml-auto">🖨 {{ __('Open & test print') }}</a></div>
            <div class="rounded-xl bg-slate-100 p-4 flex justify-center"><iframe src="{{ route('setup.bill.preview') }}" class="bg-white shadow rounded" style="width:{{ \App\Support\Features::setting('receipt.paper')==='A5' ? '560px' : (\App\Support\Features::setting('receipt.paper')==='58' ? '240px' : '330px') }};height:620px;border:0"></iframe></div>
            <div class="text-xs text-slate-500 mt-2">{{ __('Thermal printer tip: in the print window choose your POS printer, paper “80 mm” (or 58 mm), margins “None”, and turn off “Headers and footers”.') }}</div>
          </div>
        @endif
        @if($title === 'Home delivery')
          <div class="mt-5 border-t pt-4">
            <div class="font-semibold">{{ __('Rider bonus per delivery, branch by branch') }}</div>
            <div class="text-xs text-slate-500 mb-2">{{ __('Leave empty to use the default above. The rate at the time of delivery is saved with each delivery.') }}</div>
            <div class="grid sm:grid-cols-2 gap-2">
              @foreach(\App\Models\Location::where('type', 'BRANCH')->orderBy('name')->get() as $b)
                <label class="flex items-center gap-2 rounded-lg border p-2"><span class="flex-1 text-sm">{{ $b->name }}</span><span class="text-slate-400">৳</span><input type="number" step="any" min="0" name="branch_rate[{{ $b->id }}]" value="{{ $b->delivery_rate !== null ? rtrim(rtrim(number_format($b->delivery_rate, 2, '.', ''), '0'), '.') : '' }}" placeholder="{{ (float) \App\Support\Features::setting('delivery.rate_default', 50) }}" class="inp !w-24 !py-1 text-right"></label>
              @endforeach
            </div>
            <div class="text-xs text-slate-500 mt-3">{{ __('Riders: in Employees, tick “Can do home delivery” on waiters / delivery staff. Online team: give people the “Online Support (orders)” role.') }} · <a href="{{ route('delivery.index') }}" class="text-brand-700 font-semibold">{{ __('Open the delivery board') }}</a></div>
          </div>
        @endif
        @if($title === 'Requests & approvals')
          <div class="mt-4 text-sm rounded-lg bg-slate-50 border p-3 flex flex-wrap items-center gap-2">{{ __('Who approves, who pays an advance and who closes each kind of request is designed in the flow designer.') }}
            <a href="{{ route('setup.rules') }}" class="btn btn-dark btn-sm ml-auto">⚙ {{ __('Open approval flows') }}</a></div>
        @endif
        @if($title === 'Members & referral commission')
          <div class="mt-4 text-sm rounded-lg bg-slate-50 border p-3 flex flex-wrap items-center gap-2">{{ __('Owners, partners, vendors and premium members: add them or import an Excel file, print their QR cards, and set the commission % for all food or per food category, type by type.') }}
            <a href="{{ route('members.index') }}" class="btn btn-dark btn-sm ml-auto">👥 {{ __('Open members') }}</a> <a href="{{ route('members.rules') }}" class="btn btn-light btn-sm">% {{ __('Commission rates') }}</a></div>
        @endif
        @if($title === 'Fixed assets')
          <div class="mt-4 text-sm rounded-lg bg-slate-50 border p-3 flex flex-wrap items-center gap-2">{{ __('Register fridges, ovens, ACs, furniture and vehicles, print barcode labels and follow their depreciation.') }}
            <a href="{{ route('assets.index') }}" class="btn btn-dark btn-sm ml-auto">🏷 {{ __('Open fixed assets') }}</a></div>
        @endif
        @if($title === 'Profit share & wallets')
          <div class="mt-4 text-sm rounded-lg bg-slate-50 border p-3 flex flex-wrap items-center gap-2">{{ __('Which products share profit, how much to the waiter and to each role, branch by branch.') }}
            <a href="{{ route('share.rules') }}" class="btn btn-dark btn-sm ml-auto">💰 {{ __('Open profit share rules') }}</a> <a href="{{ route('wallet.withdrawals') }}" class="btn btn-light btn-sm">{{ __('Withdrawal requests') }}</a></div>
        @endif
        @if($title === 'Attendance')
          @php($methods = \App\Support\AttendanceRules::methods())
          <div class="mt-5 border-t pt-4">
            <div class="font-semibold">{{ __('How each role checks in') }}</div>
            <div class="text-xs text-slate-500 mb-2">{{ __('GPS = on their own phone inside the branch area. Face = scanned on the branch phone (cashier / manager). Both = either works.') }}</div>
            <div class="grid sm:grid-cols-2 gap-2">
              @foreach(\App\Models\Role::orderBy('name')->get() as $role)
                <label class="flex items-center gap-2 rounded-lg border p-2"><span class="flex-1 text-sm">{{ $role->name }}</span>
                  <select name="att_method[{{ $role->key }}]" class="inp !w-32 !py-1">@foreach(['BOTH' => 'GPS or face', 'GPS' => 'GPS only', 'FACE' => 'Face only'] as $k => $v)<option value="{{ $k }}" @selected(($methods[$role->key] ?? 'BOTH') === $k)>{{ __($v) }}</option>@endforeach</select></label>
              @endforeach
            </div>
            <div class="text-xs text-slate-500 mt-2">{{ __('Role keys for the face phone setting') }}: {{ \App\Models\Role::pluck('key')->join(', ') }}</div>
          </div>
        @endif
        @if($title === 'Mobile app')
          <div class="mt-4 text-sm rounded-lg bg-slate-50 border p-3">{{ __('Phones will be told to use') }}: <b>{{ \App\Support\Brand::serverUrl() }}</b> · <a href="{{ route('app.guide') }}" target="_blank" class="text-brand-700 font-semibold">{{ __('Open the app setup guide') }}</a></div>
        @endif
      </div>
    @endforeach
    <button class="btn btn-primary mt-5">{{ __('Save settings') }}</button>
  </form>
</div>
@endsection
