<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('Member cards') }}</title>
<link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600;700&family=Inter:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body { margin: 0; font-family: Inter, 'Hind Siliguri', sans-serif; background: #f1f5f9; color: #0f172a; }
  .bar { padding: 10px; background: #0f172a; color: #fff; display: flex; gap: 10px; align-items: center; font-size: 13px; }
  .bar button { background: #ea580c; color: #fff; border: 0; border-radius: 8px; padding: 8px 14px; font-weight: 700; cursor: pointer; }
  .sheet { display: flex; flex-wrap: wrap; gap: 5mm; padding: 8mm; }
  /* bank-card size 85.6 × 54 mm */
  .card { width: 85.6mm; height: 54mm; box-sizing: border-box; border-radius: 3.5mm; background: linear-gradient(135deg, #7c2d12, #ea580c); color: #fff; padding: 4mm; display: flex; gap: 3mm; overflow: hidden; position: relative; }
  .l { flex: 1; display: flex; flex-direction: column; min-width: 0; }
  .co { font-weight: 700; font-size: 12px; letter-spacing: .4px; display: flex; align-items: center; gap: 2mm; }
  .co img { height: 7mm; width: 7mm; object-fit: contain; background: #fff; border-radius: 1.5mm; }
  .ty { margin-top: 2mm; display: inline-block; background: rgba(255,255,255,.2); border-radius: 99px; padding: .6mm 2.4mm; font-size: 9px; font-weight: 700; text-transform: uppercase; letter-spacing: .6px; align-self: flex-start; }
  .nm { margin-top: auto; font-size: 14px; font-weight: 700; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .ph { font-family: monospace; font-size: 13px; letter-spacing: .5px; }
  .id { font-size: 9px; opacity: .8; }
  .r { width: 27mm; display: flex; flex-direction: column; align-items: center; justify-content: center; }
  .qr { background: #fff; padding: 1.4mm; border-radius: 2mm; } .qr img, .qr canvas { width: 23mm !important; height: 23mm !important; display: block; }
  .hint { font-size: 7.5px; text-align: center; margin-top: 1mm; opacity: .9; }
  @media print { @page { size: A4 portrait; margin: 8mm; } body { background: #fff; } .bar { display: none; } .sheet { padding: 0; } .card { -webkit-print-color-adjust: exact; print-color-adjust: exact; break-inside: avoid; } }
</style>
</head>
<body>
<div class="bar"><button onclick="window.print()">🖨 {{ __('Print') }} {{ $list->count() }} {{ __('cards') }}</button><span>{{ __('A4, 10 cards a page. The QR holds the member’s mobile number: the waiter scans it in the app, the cashier types the number in the POS.') }}</span></div>
<div class="sheet">
  @foreach($list as $m)
    <div class="card">
      <div class="l">
        <div class="co">@if(\App\Support\Brand::logoUrl())<img src="{{ \App\Support\Brand::logoUrl() }}" alt="">@endif {{ \App\Support\Brand::name() }}</div>
        <div class="ty">{{ $types[$m->member_type] ?? $m->member_type }}</div>
        <div class="nm">{{ $m->name }}</div>
        <div class="ph">{{ $m->phone }}</div>
        <div class="id">{{ $m->employee_code }}</div>
      </div>
      <div class="r"><div class="qr" data-qr="{{ \App\Services\MemberService::card($m) }}"></div><div class="hint">{{ __('Show this card when you order') }}</div></div>
    </div>
  @endforeach
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>document.querySelectorAll('[data-qr]').forEach(d => { try { new QRCode(d, {text: d.dataset.qr, width: 128, height: 128, correctLevel: QRCode.CorrectLevel.M}) } catch (e) {} });</script>
</body>
</html>
