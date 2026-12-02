@php($dims = ['50x30' => [50, 30, 9], '60x40' => [60, 40, 11], 'A4' => [64, 33, 10]][$size] ?? [50, 30, 9])
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $title }}</title>
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600;700&family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body { margin: 0; font-family: Inter, 'Hind Siliguri', sans-serif; color: #000; background: #f1f5f9; }
  .bar { padding: 10px; background: #0f172a; color: #fff; display: flex; flex-wrap: wrap; gap: 10px; align-items: center; font-size: 13px; }
  .bar button, .bar a { background: #ea580c; color: #fff; border: 0; border-radius: 8px; padding: 8px 14px; font-weight: 700; cursor: pointer; text-decoration: none; font-size: 13px; }
  .bar a.alt { background: #334155; }
  .sheet { display: flex; flex-wrap: wrap; gap: {{ $size === 'A4' ? '0' : '4mm' }}; padding: 6mm; {{ $size === 'A4' ? 'width: 192mm; background:#fff;' : '' }} }
  .lab { width: {{ $dims[0] }}mm; height: {{ $dims[1] }}mm; box-sizing: border-box; border: 1px dashed #94a3b8; background: #fff; padding: 1.2mm 1.6mm; overflow: hidden; display: flex; gap: 1.2mm; font-size: {{ $dims[2] - 1 }}px; line-height: 1.2; }
  .main { flex: 1; min-width: 0; display: flex; flex-direction: column; }
  .co { font-size: {{ $dims[2] - 2 }}px; font-weight: 600; text-transform: uppercase; color: #333; white-space: nowrap; overflow: hidden; }
  .nm { font-weight: 700; font-size: {{ $dims[2] + 1 }}px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .sub { font-family: 'Hind Siliguri', Inter, sans-serif; font-size: {{ $dims[2] - 1 }}px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; color: #222; }
  .bc { margin-top: auto; width: 100%; } .bc svg { width: 100%; height: {{ round($dims[1] * 0.42) }}mm; display: block; }
  .qr { width: {{ round($dims[1] * 0.62) }}mm; display: flex; flex-direction: column; align-items: center; justify-content: center; }
  .qr img, .qr canvas { width: 100% !important; height: auto !important; }
  .ex { font-size: {{ $dims[2] - 2 }}px; font-weight: 700; text-align: right; }
  @media print {
    @page { size: {{ $size === 'A4' ? 'A4 portrait' : $dims[0].'mm '.$dims[1].'mm' }}; margin: 0; }
    body { background: #fff; } .bar { display: none; }
    .sheet { padding: {{ $size === 'A4' ? '6mm' : '0' }}; gap: 0; }
    .lab { border: {{ $size === 'A4' ? '1px dashed #cbd5e1' : '0' }}; {{ $size === 'A4' ? '' : 'page-break-after: always;' }} }
  }
</style>
</head>
<body>
<div class="bar">
  <button onclick="window.print()">🖨 Print {{ count($labels) }} label{{ count($labels) === 1 ? '' : 's' }}</button>
  @foreach(['50x30' => '50×30 mm', '60x40' => '60×40 mm', 'A4' => 'A4 sheet'] as $k => $v)
    <a class="{{ $size === $k ? '' : 'alt' }}" href="{{ request()->fullUrlWithQuery(['size' => $k]) }}">{{ $v }}</a>
  @endforeach
  <span>{{ $title }} · {{ __('scan the barcode with a scanner or the phone camera to open it') }}</span>
</div>
<div class="sheet">
  @forelse($labels as $i => $l)
    <div class="lab">
      <div class="main">
        <div class="co">{{ \App\Support\Brand::name() }}</div>
        <div class="nm">{{ $l['title'] }}</div>
        @if($l['sub'])<div class="sub">{{ $l['sub'] }}</div>@endif
        <div class="bc"><svg class="barcode" data-code="{{ $l['code'] }}"></svg></div>
      </div>
      @if($l['qr'])<div class="qr"><div class="q" data-qr="{{ $l['qr'] }}"></div><div class="ex">{{ $l['extra'] }}</div></div>
      @elseif($l['extra'])<div class="ex" style="align-self:flex-start">{{ $l['extra'] }}</div>@endif
    </div>
  @empty
    <p style="padding:20px">Nothing to print.</p>
  @endforelse
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jsbarcode/3.11.6/JsBarcode.all.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
  document.querySelectorAll('svg.barcode').forEach(s => { try { JsBarcode(s, s.dataset.code, {format: 'CODE128', height: 40, width: 1.4, fontSize: 13, margin: 0, textMargin: 0}) } catch (e) {} });
  document.querySelectorAll('[data-qr]').forEach(d => { try { new QRCode(d, {text: d.dataset.qr, width: 96, height: 96, correctLevel: QRCode.CorrectLevel.M}) } catch (e) {} });
</script>
</body>
</html>
