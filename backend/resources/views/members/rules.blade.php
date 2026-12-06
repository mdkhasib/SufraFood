@extends('layouts.app')
@section('title', __('Member discount & commission'))
@section('content')
@php($val = fn ($t, $c, $m, $f) => optional($rules->first(fn ($x) => $x->member_type === $t && $x->category === $c && $x->applies_to === $m))->{$f})
@php($num = fn ($v) => $v === null ? '' : rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.'))
<div class="card p-4 mb-4 text-sm text-slate-600 space-y-1">
  <div>{{ __('A bill can carry a member’s mobile number (typed by the cashier, or the QR on their card scanned by the waiter). Then choose who is eating:') }}</div>
  <div>👤 <b>{{ __('The member himself / herself') }}</b> — {{ __('the member gets this discount on the bill and this commission in the wallet.') }}</div>
  <div>👨‍👩‍👧 <b>{{ __('Friends & family of the member') }}</b> — {{ __('the guests get this (usually smaller) discount and the member gets this commission.') }}</div>
  <div class="text-xs text-slate-500">{{ __('Rates are % of the food on the bill, category by category. “All food” is used for every category whose two boxes are empty; put 0 to give nothing for a category. Commission is counted after all discounts, before VAT, and paid when the bill is paid.') }}</div>
  <div class="rounded-lg bg-amber-50 border border-amber-200 px-2 py-1.5 text-amber-900">🔒 {{ __('Company limits') }}: {{ __('member discount at most') }} <b>{{ \App\Services\MemberService::maxDiscount() }}%</b> · {{ __('commission at most') }} <b>{{ \App\Services\MemberService::maxCommission() }}%</b> · {{ __('total discount on one bill (cashier + member) at most') }} <b>{{ \App\Services\PosService::maxDiscountPercent() }}%</b>@if((float) \App\Support\Features::setting('pos.max_discount_amount', 0) > 0) / ৳{{ number_format((float) \App\Support\Features::setting('pos.max_discount_amount', 0)) }}@endif.
    @if(\App\Support\Features::canCompanySettings(auth()->user()))<a href="{{ route('setup.settings') }}" class="text-brand-700 underline">{{ __('Change in Company settings') }}</a>@endif</div>
  @unless(\App\Services\MemberService::on())<div class="text-red-700 font-semibold">{{ __('Member discount & commission are switched OFF in Company settings → Members & referral commission.') }}</div>@endunless
</div>
<form method="post" action="{{ route('members.rules.save') }}" x-data="{tab: @js(array_key_first($types))}">@csrf
  <div class="flex flex-wrap gap-2 mb-3">
    @foreach($types as $k => $n)<button type="button" class="btn" :class="tab==='{{ $k }}' ? 'btn-dark' : 'btn-light'" @click="tab='{{ $k }}'">{{ $n }}</button>@endforeach
    <button class="btn btn-primary ml-auto">{{ __('Save rates') }}</button>
  </div>
  @foreach($types as $k => $n)
    <div class="card overflow-x-auto" x-show="tab==='{{ $k }}'" @if(!$loop->first) x-cloak @endif>
      <table class="t text-sm">
        <tr><th rowspan="2" class="align-bottom">{{ __('Food') }}</th>
          <th colspan="2" class="text-center bg-orange-50">👤 {{ $n }} {{ __('himself / herself') }}</th>
          <th colspan="2" class="text-center bg-sky-50">👨‍👩‍👧 {{ __('Friends & family of the') }} {{ strtolower($n) }}</th></tr>
        <tr><th class="text-center bg-orange-50">{{ __('Discount %') }}</th><th class="text-center bg-orange-50">{{ __('Commission %') }}</th>
          <th class="text-center bg-sky-50">{{ __('Guest discount %') }}</th><th class="text-center bg-sky-50">{{ __('Member commission %') }}</th></tr>
        @foreach(array_merge([null], $cats->all()) as $c)
          @php($key = $c ?? '_all')
          <tr class="{{ $c === null ? 'bg-amber-50 font-semibold' : '' }}">
            <td>{{ $c ?? __('All food') }}</td>
            @foreach(['SELF', 'GUEST'] as $m)
              @foreach(['d' => 'discount_percent', 'c' => 'percent'] as $f => $col)
                <td><input type="number" step="any" min="0" max="{{ $f === 'd' ? \App\Services\MemberService::maxDiscount() : \App\Services\MemberService::maxCommission() }}" name="r[{{ $k }}][{{ $m }}][{{ $key }}][{{ $f }}]" value="{{ $num($val($k, $c, $m, $col)) }}" class="inp !py-1 text-center" placeholder="{{ $c === null ? '0' : __('all food') }}"></td>
              @endforeach
            @endforeach
          </tr>
        @endforeach
      </table>
    </div>
  @endforeach
  <div class="mt-3 flex items-center gap-3"><button class="btn btn-primary">{{ __('Save rates') }}</button><a href="{{ route('setup.settings') }}" class="text-sm text-brand-700">{{ __('Member types are set in Company settings') }}</a></div>
</form>
@endsection
