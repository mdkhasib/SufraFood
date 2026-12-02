@extends('layouts.app')
@section('title', __('Stock item barcodes'))
@section('content')
<form method="get" action="{{ route('assets.item_labels') }}" target="_blank" x-data="{q:'', all:0}">
<div class="card p-3 mb-3 flex flex-wrap items-end gap-2 text-sm">
  <div><label class="lbl">{{ __('Find') }}</label><input x-model="q" class="inp !w-56" placeholder="{{ __('name or code…') }}"></div>
  <div><label class="lbl">{{ __('Labels for every shown item') }}</label><input type="number" min="0" x-model.number="all" class="inp !w-24"></div>
  <button type="button" class="btn btn-light" @click="document.querySelectorAll('tr[data-name]').forEach(r=>{ if(r.style.display!=='none') r.querySelector('input').value=all })">{{ __('Fill') }}</button>
  <div><label class="lbl">{{ __('Label size') }}</label><select name="size" class="inp !w-36"><option value="50x30">50×30 mm</option><option value="60x40">60×40 mm</option><option value="A4">A4 sheet</option></select></div>
  <button class="btn btn-primary ml-auto">🖨 {{ __('Make labels') }}</button>
</div>
<div class="card p-3 mb-3 text-xs text-slate-600">{{ __('The barcode is the item code. Stick it on shelves, boxes and bins: scanning it in Stock or in the POS search box finds the item.') }}</div>
<div class="card overflow-x-auto"><table class="t text-sm">
  <tr><th>{{ __('Code') }}</th><th>{{ __('Item') }}</th><th>{{ __('Type') }}</th><th>{{ __('Category') }}</th><th class="w-28">{{ __('Labels') }}</th></tr>
  @foreach($items as $it)
    <tr data-name="{{ strtolower($it->name.' '.$it->code) }}" x-show="!q || $el.dataset.name.includes(q.toLowerCase())">
      <td class="font-mono">{{ $it->code }}</td><td>{{ $it->name }} <span class="text-slate-400">{{ $it->name_bn }}</span></td><td>{{ $it->type }}</td><td>{{ $it->category }}</td>
      <td><input type="number" min="0" max="200" name="qty[{{ $it->id }}]" class="inp !py-1" placeholder="0"></td>
    </tr>
  @endforeach
</table></div>
</form>
@endsection
