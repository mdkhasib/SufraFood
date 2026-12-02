@extends('layouts.app')
@section('title', __('Referral commission rates'))
@section('content')
@php($rate = fn ($t, $c) => optional($rules->first(fn ($x) => $x->member_type === $t && $x->category === $c))->percent)
<div class="card p-4 mb-4 text-sm text-slate-600">
  {{ __('When a POS bill or a waiter’s order carries a member’s mobile number (typed, or scanned from their QR card), the member gets this % of the food on the bill (after discount, before VAT) in their wallet when the bill is paid.') }}
  {{ __('“All food” is used for every category that has no rate of its own. Leave a box empty to use the all-food rate; put 0 to pay nothing for that category.') }}
  @unless(\App\Services\MemberService::on())<div class="mt-2 text-red-700 font-semibold">{{ __('Referral commission is switched OFF in Company settings → Members & referral commission.') }}</div>@endunless
</div>
<form method="post" action="{{ route('members.rules.save') }}" class="card overflow-x-auto">@csrf
  <table class="t text-sm">
    <tr><th>{{ __('Food') }}</th>@foreach($types as $k => $n)<th class="text-center">{{ $n }} %</th>@endforeach</tr>
    <tr class="bg-orange-50"><td class="font-semibold">{{ __('All food') }}</td>@foreach($types as $k => $n)<td><input type="number" step="any" min="0" max="100" name="rate[{{ $k }}][_all]" value="{{ $rate($k, null) }}" class="inp !py-1 text-center" placeholder="0"></td>@endforeach</tr>
    @foreach($cats as $c)
      <tr><td>{{ $c }}</td>@foreach($types as $k => $n)<td><input type="number" step="any" min="0" max="100" name="rate[{{ $k }}][{{ $c }}]" value="{{ $rate($k, $c) }}" class="inp !py-1 text-center" placeholder="{{ __('all-food rate') }}"></td>@endforeach</tr>
    @endforeach
  </table>
  <div class="p-3 flex items-center gap-3"><button class="btn btn-primary">{{ __('Save rates') }}</button><a href="{{ route('setup.settings') }}" class="text-sm text-brand-700">{{ __('Member types are set in Company settings') }}</a></div>
</form>
@endsection
