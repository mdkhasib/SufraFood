@php($dims = ['50x30' => [50, 30, 9], '60x40' => [60, 40, 11], 'A4' => [64, 33, 10]][$size] ?? [50, 30, 9])
<!doctype html>
<html lang="bn">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $b->batch_no }} · {{ $b->item->name }}</title>
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600;700&family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body { margin: 0; font-family: Inter, 'Hind Siliguri', sans-serif; color: #000; background: #f1f5f9; }
  .bar { padding: 10px; background: #0f172a; color: #fff; display: flex; gap: 10px; align-items: center; font-size: 13px; }
  .bar button { background: #ea580c; color: #fff; border: 0; border-radius: 8px; padding: 8px 14px; font-weight: 700; cursor: pointer; }
  .sheet { display: flex; flex-wrap: wrap; gap: {{ $size === 'A4' ? '0' : '4mm' }}; padding: 6mm; {{ $size === 'A4' ? 'width: 192mm; background:#fff;' : '' }} }
  .lab { width: {{ $dims[0] }}mm; height: {{ $dims[1] }}mm; box-sizing: border-box; border: 1px dashed #94a3b8; background: #fff; padding: 1.6mm 2mm; overflow: hidden; display: flex; flex-direction: column; font-size: {{ $dims[2] - 1 }}px; line-height: 1.25; }
  .co { font-size: {{ $dims[2] - 2 }}px; font-weight: 600; text-transform: uppercase; letter-spacing: .3px; color: #333; display: flex; justify-content: space-between; }
  .nm { font-weight: 700; font-size: {{ $dims[2] + 2 }}px; margin: .6mm 0; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .bn { font-family: 'Hind Siliguri', sans-serif; font-weight: 600; font-size: {{ $dims[2] }}px; }
  .row { display: flex; justify-content: space-between; } .row b { font-weight: 700; }
  .exp { margin-top: auto; border-top: 1px solid #000; padding-top: .6mm; font-weight: 700; font-size: {{ $dims[2] }}px; display: flex; justify-content: space-between; }
  .no { font-family: monospace; font-size: {{ $dims[2] - 2 }}px; }
  @media print {
    @page { size: {{ $size === 'A4' ? 'A4 portrait' : $dims[0].'mm '.$dims[1].'mm' }}; margin: 0; }
    body { background: #fff; } .bar { display: none; }
    .sheet { padding: {{ $size === 'A4' ? '6mm' : '0' }}; gap: 0; }
    .lab { border: {{ $size === 'A4' ? '1px dashed #cbd5e1' : '0' }}; {{ $size === 'A4' ? '' : 'page-break-after: always;' }} }
  }
</style>
</head>
<body>
<div class="bar"><button onclick="window.print()">🖨 Print {{ $n }} label{{ $n > 1 ? 's' : '' }}</button>
  <span>{{ $b->item->name }} · {{ $b->batch_no }} · {{ __('label size') }} {{ $size }} · {{ __('printer: label size, margins none') }}</span>
  <form style="margin-left:auto" method="get"><input type="number" name="n" min="1" max="200" value="{{ $n }}" style="width:60px"> <button type="submit">{{ __('labels') }}</button></form></div>
<div class="sheet">
  @for($i = 0; $i < $n; $i++)
    <div class="lab">
      <div class="co"><span>{{ \App\Support\Brand::name() }}</span><span>{{ $b->location->name }}</span></div>
      <div class="nm">{{ $b->item->name }} <span class="bn">{{ $b->item->name_bn }}</span></div>
      <div class="row"><span>উৎপাদন / MFG</span><b>{{ $b->produced_at->format('d/m/Y h:i A') }}</b></div>
      @if($b->qty)<div class="row"><span>{{ __('Qty') }}</span><b>{{ rtrim(rtrim(number_format($b->qty, 3), '0'), '.') }} {{ $b->item->unit }}</b></div>@endif
      <div class="exp"><span>মেয়াদ / EXP</span><span>{{ $b->expires_at?->format('d/m/Y h:i A') }}</span></div>
      <div class="no">{{ $b->batch_no }}</div>
    </div>
  @endfor
</div>
</body>
</html>
