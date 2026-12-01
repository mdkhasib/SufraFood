@extends('layouts.app')
@section('title', __('Profit share rules'))
@section('content')
<div class="card p-4 mb-4 text-sm text-slate-600 flex flex-wrap items-center gap-3">
  <div class="flex-1 min-w-[260px]">{{ __('Push a product by sharing its profit: for each portion sold, a fixed ৳ to the waiter who took the order, and ৳ to each person of a role who checked in at that branch that day. A branch rule wins over the “every branch” rule. Money goes to the staff wallets when the bill is paid.') }}</div>
  <div class="text-right"><div class="text-xs text-slate-500">{{ __('Shared this month') }}</div><div class="text-xl font-bold">৳{{ number_format($paid) }}</div></div>
  @if(! \App\Services\WalletService::on())<div class="w-full rounded bg-amber-50 border border-amber-200 text-amber-900 px-3 py-2">{{ __('Profit share is OFF in Company settings → Profit share & wallets.') }}</div>@endif
</div>
<div class="card overflow-x-auto mb-5">
  <table class="t text-sm">
    <tr><th>{{ __('Product') }}</th><th>{{ __('Branch') }}</th><th>{{ __('Waiter (order taker)') }}</th><th>{{ __('Each role') }}</th><th></th></tr>
    @forelse($rules as $rule)
      <tr class="{{ $rule->active ? '' : 'opacity-50' }}">
        <td class="font-medium">{{ $rule->item->name }} <span class="text-xs text-slate-400">৳{{ number_format($rule->item->sale_price) }}</span></td>
        <td>{{ $rule->location?->name ?? __('Every branch') }}</td>
        <td>{{ $rule->waiter_amount > 0 ? '৳'.number_format($rule->waiter_amount, 2) : '—' }}</td>
        <td>@forelse((array) $rule->role_amounts as $k => $a)<span class="badge bg-slate-100 mr-1">{{ $roles[$k] ?? $k }} ৳{{ number_format($a, 2) }}</span>@empty — @endforelse</td>
        <td><form method="post" action="{{ route('share.rules.toggle', $rule) }}">@csrf<button class="btn btn-light btn-sm">{{ $rule->active ? '✓ on' : 'off' }}</button></form></td>
      </tr>
    @empty <tr><td colspan="5" class="text-center text-slate-400 py-6">{{ __('No product shares profit yet') }}</td></tr> @endforelse
  </table>
</div>
<form method="post" action="{{ route('share.rules.save') }}" class="card p-5 grid sm:grid-cols-3 gap-3" x-data="{roles:[{role:'',amount:''}]}">@csrf
  <div class="sm:col-span-3 font-semibold">+ {{ __('Share the profit of a product') }}</div>
  <div><label class="lbl">{{ __('Product (menu item)') }}</label><select name="item_id" class="inp" required>@foreach($items as $i)<option value="{{ $i->id }}">{{ $i->name }} · ৳{{ number_format($i->sale_price) }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('Branch') }}</label><select name="location_id" class="inp"><option value="">{{ __('Every branch') }}</option>@foreach($branches as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('৳ per portion to the waiter who took the order') }}</label><input name="waiter_amount" type="number" step="any" min="0" class="inp" placeholder="e.g. 2"></div>
  <div class="sm:col-span-3">
    <label class="lbl">{{ __('৳ per portion to each person of a role working at that branch') }}</label>
    <template x-for="(r,i) in roles" :key="i"><div class="flex gap-2 mb-2">
      <select class="inp !w-64" :name="'roles['+i+'][role]'" x-model="r.role"><option value="">— {{ __('role') }} —</option>@foreach($roles as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select>
      <input class="inp !w-32" type="number" step="any" min="0" :name="'roles['+i+'][amount]'" x-model="r.amount" placeholder="e.g. 3">
      <button type="button" class="btn btn-light btn-sm" @click="roles.splice(i,1)">✕</button></div></template>
    <button type="button" class="btn btn-light btn-sm" @click="roles.push({role:'',amount:''})">+ {{ __('role') }}</button>
  </div>
  <div class="sm:col-span-3"><button class="btn btn-primary">{{ __('Save') }}</button> <span class="text-xs text-slate-500">{{ __('Saving the same product + branch again replaces its amounts.') }}</span></div>
</form>
@endsection
