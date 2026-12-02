@extends('layouts.app')
@section('title', $a->code.' · '.$a->name)
@section('content')
<div class="grid lg:grid-cols-3 gap-4">
  <div class="card p-5 lg:col-span-2">
    <div class="flex flex-wrap items-start gap-4">
      <div class="flex-1 min-w-[240px]">
        <div class="font-mono text-sm text-slate-500">{{ $a->code }}</div>
        <div class="text-xl font-bold">{{ $a->name }}</div>
        <div class="text-sm text-slate-600">{{ $a->category }} {{ $a->serial_no ? '· SN '.$a->serial_no : '' }}</div>
        <div class="mt-2">{!! \App\Support\Ui::badge($a->status) !!}</div>
      </div>
      <div class="text-center"><svg id="bc"></svg><div><a class="btn btn-light btn-sm" target="_blank" href="{{ route('assets.labels', ['ids' => [$a->id]]) }}">🏷 {{ __('Print label') }}</a></div></div>
    </div>
    <table class="t text-sm mt-4">
      <tr><td class="text-slate-500 w-44">{{ __('Location') }}</td><td>{{ $a->location?->name ?? '—' }}</td></tr>
      <tr><td class="text-slate-500">{{ __('In the care of') }}</td><td>{{ $a->custodian?->name ?? '—' }}</td></tr>
      <tr><td class="text-slate-500">{{ __('Vendor') }}</td><td>{{ $a->vendor?->name ?? '—' }}</td></tr>
      <tr><td class="text-slate-500">{{ __('Bought') }}</td><td>{{ $a->purchase_date->format('d M Y') }} · ৳{{ number_format($a->cost, 2) }} {{ $a->posted ? '· '.__('in the accounts') : '' }}</td></tr>
      <tr><td class="text-slate-500">{{ __('Depreciation') }}</td><td>{{ $a->method === 'DB' ? __('Declining balance').' '.$a->db_rate.'% / '.__('year') : __('Straight line').' · '.$a->useful_life_months.' '.__('months') }} · {{ __('scrap value') }} ৳{{ number_format($a->salvage_value) }} · {{ __('next month') }} ৳{{ number_format($monthly, 2) }}</td></tr>
      <tr><td class="text-slate-500">{{ __('Depreciated so far') }}</td><td>৳{{ number_format($a->accumulated, 2) }} {{ $a->last_period ? '('.__('up to').' '.$a->last_period.')' : '' }}</td></tr>
      <tr><td class="text-slate-500">{{ __('Book value') }}</td><td class="text-lg font-bold">৳{{ number_format($a->bookValue(), 2) }}</td></tr>
      @if($a->status === 'DISPOSED')<tr><td class="text-slate-500">{{ __('Disposed') }}</td><td>{{ $a->disposed_at?->format('d M Y') }} · ৳{{ number_format($a->disposal_amount) }} · {{ $a->disposal_note }}</td></tr>@endif
      @if($a->notes)<tr><td class="text-slate-500">{{ __('Notes') }}</td><td>{{ $a->notes }}</td></tr>@endif
    </table>
  </div>

  <div class="space-y-3">
    @if($canManage && $a->status !== 'DISPOSED')
    <form method="post" action="{{ route('assets.act', $a) }}" class="card p-4 space-y-2">@csrf<input type="hidden" name="do" value="transfer">
      <div class="font-semibold">🚚 {{ __('Move / hand over') }}</div>
      <select name="location_id" class="inp">@foreach($locations as $l)<option value="{{ $l->id }}" @selected($a->location_id === $l->id)>{{ $l->name }}</option>@endforeach</select>
      <select name="custodian_id" class="inp"><option value="">{{ __('nobody in particular') }}</option>@foreach($people as $p)<option value="{{ $p->id }}" @selected($a->custodian_id === $p->id)>{{ $p->name }} ({{ $p->employee_code }})</option>@endforeach</select>
      <input name="note" class="inp" placeholder="{{ __('note') }}"><button class="btn btn-dark btn-sm">{{ __('Save') }}</button>
    </form>
    <form method="post" action="{{ route('assets.act', $a) }}" class="card p-4 space-y-2">@csrf<input type="hidden" name="do" value="status">
      <div class="font-semibold">🛠 {{ __('Condition') }}</div>
      <select name="status" class="inp">@foreach(['ACTIVE' => 'In use', 'REPAIR' => 'Under repair', 'LOST' => 'Lost / missing'] as $k => $v)<option value="{{ $k }}" @selected($a->status === $k)>{{ __($v) }}</option>@endforeach</select>
      <input name="note" class="inp" placeholder="{{ __('what happened') }}"><button class="btn btn-dark btn-sm">{{ __('Save') }}</button>
    </form>
    <form method="post" action="{{ route('assets.act', $a) }}" class="card p-4 space-y-2" onsubmit="return confirm(@js(__('Sell / write off this asset? This cannot be undone.')))">@csrf<input type="hidden" name="do" value="dispose">
      <div class="font-semibold">💸 {{ __('Sell or write off') }}</div>
      <input type="number" step="any" name="amount" value="0" class="inp" placeholder="{{ __('sold for ৳ (0 = write off)') }}">
      <select name="money_account_id" class="inp"><option value="">{{ __('money received into…') }}</option>@foreach($money as $m)<option value="{{ $m->id }}">{{ $m->name }}</option>@endforeach</select>
      <input name="note" class="inp" placeholder="{{ __('buyer / reason') }}"><button class="btn btn-light btn-sm text-red-700">{{ __('Dispose') }}</button>
    </form>
    @endif
    @if($a->status !== 'DISPOSED')
    <form method="post" action="{{ route('assets.act', $a) }}" class="card p-4 flex gap-2">@csrf<input type="hidden" name="do" value="check">
      <input name="note" class="inp" placeholder="{{ __('asset check: seen, condition…') }}"><button class="btn btn-light btn-sm whitespace-nowrap">✓ {{ __('Seen it') }}</button>
    </form>
    @endif
  </div>
</div>

<div class="grid lg:grid-cols-2 gap-4 mt-4">
  <div class="card p-4"><div class="font-semibold mb-2">📉 {{ __('Depreciation schedule') }}</div>
    <div class="max-h-96 overflow-y-auto"><table class="t text-sm"><tr><th>{{ __('Month') }}</th><th class="text-right">{{ __('Amount') }}</th><th class="text-right">{{ __('Book value after') }}</th></tr>
      @forelse($a->depreciations->reverse() as $d)<tr><td>{{ $d->period }}</td><td class="text-right">৳{{ number_format($d->amount, 2) }}</td><td class="text-right">৳{{ number_format($d->book_value, 2) }}</td></tr>
      @empty<tr><td colspan="3" class="text-slate-500">{{ __('Not depreciated yet.') }}</td></tr>@endforelse
    </table></div></div>
  <div class="card p-4"><div class="font-semibold mb-2">🧾 {{ __('History') }}</div>
    <table class="t text-sm">@foreach($a->movements as $m)<tr><td class="whitespace-nowrap">{{ $m->created_at->format('d M Y') }}</td><td><b>{{ $m->type }}</b> {{ $m->from?->name && $m->to?->name && $m->from_location_id !== $m->to_location_id ? $m->from->name.' → '.$m->to->name : '' }}<div class="text-xs text-slate-500">{{ $m->note }}</div></td><td class="text-xs">{{ $m->user?->name }}</td></tr>@endforeach</table></div>
</div>
@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/jsbarcode/3.11.6/JsBarcode.all.min.js"></script>
<script>try{ JsBarcode('#bc', @js($a->code), {height:42, width:1.6, fontSize:12, margin:4}) }catch(e){}</script>
@endpush
@endsection
