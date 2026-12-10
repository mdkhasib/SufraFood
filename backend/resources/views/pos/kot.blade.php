@php
  $S = fn ($k, $d = null) => \App\Support\Features::setting($k, $d);
  $paper = (string) $S('receipt.paper', '80');
  $width = ['58' => '48mm', '80' => '72mm', 'A5' => '140mm'][$paper] ?? '72mm';
  $font = max(8, min(20, (int) $S('receipt.font_size', 12))) + 2;
  $bn = (int) $S('receipt.show_bn_names', 0);
  $qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 2), '0'), '.');
@endphp
<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>KOT {{ $o->number }}</title>
<style>
  @page{margin:0}
  *{box-sizing:border-box}
  body{font-family:ui-monospace,Consolas,'Courier New',monospace;width:{{ $width }};margin:0 auto;padding:2mm 0;font-size:{{ $font }}px;color:#000;background:#fff;line-height:1.3}
  .c{text-align:center}.b{font-weight:700}.xs{font-size:.78em}
  .hr{border-top:1px dashed #000;margin:4px 0}
  table{width:100%;border-collapse:collapse}td{padding:2px 0;vertical-align:top}td.q{width:3.2em;font-weight:800;white-space:nowrap}
  .big{font-size:1.3em;font-weight:800;letter-spacing:.04em}
  .tag{display:inline-block;border:1px solid #000;padding:0 6px;margin-top:2px;font-weight:700}
</style></head>
<body>
@if($lines->isEmpty())
  <div class="c" style="padding:6mm 0">{{ __('Nothing new for the kitchen on') }} {{ $o->number }}.</div>
@else
  <div class="c"><div class="big">KOT · {{ __('KITCHEN') }}</div>
    <div class="b">{{ $o->location?->name }}</div>
    <div class="big">{{ $o->table ? __('Table').' '.$o->table->name : str_replace('_', ' ', $o->order_type) }}</div>
    <div>{{ $o->number }} · {{ now()->format('d M H:i') }}</div>
    @if($o->status === 'STAFF' || $o->mealShares->isNotEmpty())<div class="tag">{{ __('STAFF MEAL') }} · {{ $o->eaterNames() }}</div>@endif
    @if($addOn)<div class="tag">+ {{ __('ADDED ITEMS') }}</div>@endif
    @if($reprint)<div class="tag">{{ __('REPRINT') }}</div>@endif
  </div>
  <div class="hr"></div>
  <table>
    @foreach($lines as $l)
      <tr><td class="q">{{ $qty($l->qty) }} ×</td><td><span class="b">{{ $l->item?->name }}</span>@if($bn && $l->item?->name_bn)<br><span class="xs">{{ $l->item->name_bn }}</span>@endif
        @if($l->note)<br><span class="xs">» {{ $l->note }}</span>@endif</td></tr>
    @endforeach
  </table>
  <div class="hr"></div>
  <div class="xs">{{ __('Items') }}: {{ $qty($lines->sum('qty')) }}@if($o->waiter) · {{ __('Waiter') }}: {{ $o->waiter->name }}@endif · {{ __('By') }}: {{ $by->name }}</div>
  @if($o->delivery_status)<div class="xs b">🛵 {{ __('HOME DELIVERY') }}@if($o->customer_name) · {{ $o->customer_name }}@endif</div>@endif
@endif
@if($lines->isNotEmpty())<script>window.addEventListener('load', () => setTimeout(() => { try { window.focus(); window.print() } catch (e) {} }, 200))</script>@endif
</body></html>
