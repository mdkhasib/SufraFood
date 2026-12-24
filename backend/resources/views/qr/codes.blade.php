@extends('layouts.app')
@section('title', __('Table QR codes'))
@section('content')
@php($brand = \App\Support\Brand::name())
@php($base = rtrim(\App\Support\Brand::serverUrl(), '/'))
@php($canOrder = (int) \App\Support\Features::setting('qr.allow_order', 1))
@php($canCall = (int) \App\Support\Features::setting('qr.allow_calls', 1))
@php($payOnline = (bool) \App\Services\QrOrderService::payOptions())
@php($logo = \App\Support\Brand::logoUrl())
<style>
  .qr-card { width: 100%; max-width: 360px; margin: 0 auto; border-radius: 18px; overflow: hidden; background: #fff; border: 1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,.06); display: flex; flex-direction: column }
  .qr-head { background: linear-gradient(135deg, #14532d, #166534); color: #fff; padding: 14px 16px 12px; text-align: center }
  .qr-head img { height: 34px; max-width: 170px; object-fit: contain; margin: 0 auto 4px; background: #fff; border-radius: 8px; padding: 3px 8px }
  .qr-table { font-size: 34px; font-weight: 900; line-height: 1.05; letter-spacing: .5px }
  .qr-frame { position: relative; margin: 14px auto 6px; padding: 12px; width: max-content; background: #fff }
  .qr-frame::before, .qr-frame::after, .qr-frame i::before, .qr-frame i::after { content: ""; position: absolute; width: 26px; height: 26px; border: 5px solid #65a30d }
  .qr-frame::before { top: 0; left: 0; border-right: 0; border-bottom: 0; border-top-left-radius: 10px }
  .qr-frame::after { top: 0; right: 0; border-left: 0; border-bottom: 0; border-top-right-radius: 10px }
  .qr-frame i::before { bottom: 0; left: 0; border-right: 0; border-top: 0; border-bottom-left-radius: 10px }
  .qr-frame i::after { bottom: 0; right: 0; border-left: 0; border-top: 0; border-bottom-right-radius: 10px }
  .qr-scan { text-align: center; font-weight: 800; font-size: 15px; color: #14532d }
  .qr-scan small { display: block; font-weight: 600; font-size: 13px; color: #334155 }
  .qr-steps { list-style: none; margin: 10px 14px 0; padding: 0; display: grid; gap: 7px }
  .qr-steps li { display: flex; align-items: center; gap: 10px; background: #f7fee7; border: 1px solid #d9f99d; border-radius: 12px; padding: 7px 10px; text-align: left }
  .qr-steps .ic { flex: none; width: 34px; height: 34px; border-radius: 50%; background: #65a30d; color: #fff; display: grid; place-items: center; font-size: 18px }
  .qr-steps b { display: block; font-size: 14px; color: #0f172a; line-height: 1.2 }
  .qr-steps span { display: block; font-size: 12.5px; color: #475569; line-height: 1.25 }
  .qr-foot { margin-top: auto; padding: 9px 12px 11px; text-align: center; font-size: 11.5px; color: #64748b }
  @media print {
    @page { size: A4; margin: 10mm }
    aside, header, nav, footer, .no-print { display:none !important }
    main { padding:0 !important } body { background:#fff !important }
    .qr-grid { display: grid !important; grid-template-columns: 1fr 1fr !important; gap: 8mm !important }
    .qr-card { break-inside: avoid; box-shadow: none !important; border: 1.5px dashed #94a3b8 !important; max-width: none; -webkit-print-color-adjust: exact; print-color-adjust: exact }
  }
</style>
<div class="no-print flex flex-wrap items-center gap-2 mb-4">
  @if($branches->count() > 1)
    <form><select name="location" class="inp !w-56" onchange="this.form.submit()">@foreach($branches as $b)<option value="{{ $b->id }}" @selected($b->id === $branch->id)>{{ $b->name }}</option>@endforeach</select></form>
  @endif
  <div class="text-sm text-slate-500">{{ __('Print, cut and put one on each table. Customers scan it with the phone camera.') }} {{ __('The card tells them what they can do (from Company settings → QR menu).') }}</div>
  <button class="btn btn-primary ml-auto" onclick="window.print()">🖨 {{ __('Print all') }}</button>
</div>
@if(str_starts_with($base, 'http://localhost') || str_starts_with($base, 'http://127.'))
  <div class="no-print rounded-lg bg-amber-50 border border-amber-200 text-amber-800 text-sm p-3 mb-4">{{ __('These codes point to') }} <b>{{ $base }}</b>, {{ __('which phones cannot open. Set the real address in Company settings → Mobile app (server address) before printing.') }}</div>
@endif

{{-- the printed card is in English and Bangla, whatever language this screen is in --}}
<div class="qr-grid grid sm:grid-cols-2 xl:grid-cols-3 gap-5">
  @foreach($tables as $t)
    <div class="qr-wrap {{ $t->active ? '' : 'opacity-50' }}">
      <div class="qr-card">
        <div class="qr-head">
          <img src="{{ $logo }}" alt="{{ $brand }}">
          <div class="text-[13px] opacity-90">{{ $branch->name }}</div>
          <div class="qr-table">TABLE {{ $t->name }}</div>
          <div class="text-[14px] font-semibold">টেবিল {{ $t->name }}</div>
        </div>
        <div class="qr-frame"><i></i><div class="qr" data-url="{{ $base }}/t/{{ $t->qr_token }}"></div></div>
        <div class="qr-scan">📷 Scan with your phone camera<small>ফোনের ক্যামেরা দিয়ে স্ক্যান করুন · কোনো অ্যাপ লাগবে না</small></div>
        <ul class="qr-steps">
          <li><div class="ic">📖</div><div><b>See the menu with prices</b><span>দাম সহ পুরো মেনু দেখুন</span></div></li>
          @if($canOrder)<li><div class="ic">🛒</div><div><b>Order by yourself</b><span>নিজেই অর্ডার করুন — সরাসরি কিচেনে যাবে</span></div></li>@endif
          @if($canCall)<li><div class="ic">🔔</div><div><b>Call the waiter</b><span>এক চাপে ওয়েটার ডাকুন</span></div></li>
          <li><div class="ic">🧾</div><div><b>Ask for the bill{{ $payOnline ? ' · pay by bKash / Nagad' : '' }}</b><span>বিল চান{{ $payOnline ? ' · বিকাশ / নগদে পরিশোধ করুন' : '' }}</span></div></li>@endif
        </ul>
        <div class="qr-foot">{{ $brand }} · {{ __('Thank you') }} · ধন্যবাদ</div>
      </div>
      <div class="no-print mt-2 flex justify-center gap-2 text-xs">
        <a href="{{ route('qr.table', $t->qr_token) }}" target="_blank" class="btn btn-light btn-sm">{{ __('Open') }} ↗</a>
        <form method="post" action="{{ route('qr.regenerate', $t) }}" onsubmit="return confirm('{{ __('Make a new code for this table? The old printed code stops working.') }}')">@csrf<button class="btn btn-light btn-sm">↻ {{ __('New code') }}</button></form>
      </div>
      @unless($t->active)<div class="no-print text-xs text-red-600 mt-1 text-center">{{ __('table switched off') }}</div>@endunless
    </div>
  @endforeach
  @if((int) \App\Support\Features::setting('qr.branch_qr', 1) && $branch->qr_token)
    <div class="qr-wrap">
      <div class="qr-card">
        <div class="qr-head">
          <img src="{{ $logo }}" alt="{{ $brand }}">
          <div class="qr-table !text-[26px]">{{ $branch->name }}</div>
          <div class="text-[14px] font-semibold">Welcome · স্বাগতম</div>
        </div>
        <div class="qr-frame"><i></i><div class="qr" data-url="{{ $base }}/b/{{ $branch->qr_token }}"></div></div>
        <div class="qr-scan">📷 Scan with your phone camera<small>ফোনের ক্যামেরা দিয়ে স্ক্যান করুন</small></div>
        <ul class="qr-steps">
          <li><div class="ic">🪑</div><div><b>Choose your table</b><span>আপনার টেবিল বেছে নিন</span></div></li>
          <li><div class="ic">📖</div><div><b>See the menu with prices</b><span>দাম সহ পুরো মেনু দেখুন</span></div></li>
          @if($canOrder)<li><div class="ic">🛒</div><div><b>Order by yourself</b><span>নিজেই অর্ডার করুন</span></div></li>@endif
        </ul>
        <div class="qr-foot">{{ __('For the door / counter (customer picks the table)') }}</div>
      </div>
    </div>
  @endif
</div>
@if($tables->isEmpty())<div class="card p-8 text-center text-slate-400">{{ __('No tables at this branch. Add them in Company setup → Dining tables.') }}</div>@endif
@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>document.querySelectorAll('.qr').forEach(el => { try { new QRCode(el, { text: el.dataset.url, width: 190, height: 190, correctLevel: QRCode.CorrectLevel.M }) } catch (e) { el.textContent = el.dataset.url } });</script>
@endpush
@endsection
