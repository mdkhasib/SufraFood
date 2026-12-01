@extends('layouts.app')
@section('title', __('Ready food stock report'))
@section('content')
@php($n = fn($v, $d = 0) => $v === null ? '' : (abs($v) < 0.0005 ? '–' : rtrim(rtrim(number_format($v, $d === 0 && fmod((float) $v, 1) ? 2 : $d, '.', ','), '0'), '.')))
@php($tk = fn($v) => $v === null ? '' : (abs($v) < 0.005 ? '–' : number_format($v, 0)))
<form method="get" class="card p-3 mb-4 flex flex-wrap items-end gap-3 print:hidden">
  <div><label class="lbl">{{ __('Branch') }}</label><select name="location" class="inp !w-56">
    @if($canAll)<option value="all" @selected($loc === 'all')>{{ __('All branches') }}</option>@endif
    @foreach($branches as $b)<option value="{{ $b->id }}" @selected((string) $loc === (string) $b->id)>{{ $b->name }}</option>@endforeach</select></div>
  <div><label class="lbl">{{ __('Date') }}</label><input type="date" name="date" value="{{ $date }}" class="inp"></div>
  <div><label class="lbl">{{ __('Items') }}</label><select name="category" class="inp !w-48"><option value="">{{ __('Ready food (central kitchen items)') }}</option>@foreach($categories as $c)<option value="{{ $c }}" @selected($category === $c)>{{ $c }}</option>@endforeach</select></div>
  <button class="btn btn-dark">{{ __('Show') }}</button>
  <div class="ml-auto flex gap-2">
    <button type="button" class="btn btn-primary" onclick="downloadPdf()">⬇ {{ __('Download PDF') }}</button>
    <button type="button" class="btn btn-light" onclick="window.print()">🖨 {{ __('Print') }}</button>
    <a class="btn btn-light" href="{{ request()->fullUrlWithQuery(['csv' => 1]) }}">CSV</a>
  </div>
</form>

<div id="sheet" class="bg-white">
@foreach($reports as $rep)
  <section class="sheet-page {{ ! $loop->last ? 'page-break' : '' }}">
    <div class="flex items-center gap-3 mb-2">
      @if($logo)<img src="{{ $logo }}" class="h-12 w-12 object-contain" alt="">@endif
      <div class="flex-1 text-center">
        <div class="text-lg font-bold">{{ \App\Support\Brand::name() }}</div>
        <div class="font-bold underline">ব্রাঞ্চের দৈনিক রেডি ফুড স্টক রিপোর্ট</div>
      </div>
      <div class="w-12"></div>
    </div>
    <div class="flex justify-between text-sm mb-2"><div>ব্রাঞ্চের নামঃ <b>{{ $rep['location']?->name ?? 'সকল ব্রাঞ্চ (মোট)' }}</b></div><div>তারিখঃ <b>{{ $rep['date']->format('d/m/Y') }}</b></div></div>
    <div class="rs-wrap overflow-x-auto"><table class="rs w-full">
      <thead>
        <tr>
          <th rowspan="2">নং</th><th rowspan="2">বিবরণ (A)</th><th rowspan="2">মূল্য (B)</th>
          <th>সাবেক (C)</th><th>মোট মূল্য ৳<br>D = C×B</th>
          <th>রিকুইজিশন (E)</th><th>মূল্য ৳<br>F = E×B</th>
          <th>নতুন (G)</th><th>মূল্য ৳<br>H = G×B</th>
          <th>মোট সংখ্যা<br>I = C+G</th><th>মূল্য ৳<br>J = I×B</th>
          <th>বিক্রি (সফটওয়্যার) (K)</th><th>মূল্য ৳<br>L = K×B</th>
          <th>নষ্ট (M)</th><th>মূল্য ৳<br>N = M×B</th>
          <th>রিটার্ন</th><th>রিটার্ন মূল্য ৳</th>
          <th>অবশিষ্ট থাকবে<br>O = I−(K+M+রিটার্ন)</th>
          <th>অবশিষ্ট আছে (গণনাকৃত) (P)</th><th>মূল্য ৳<br>Q = P×B</th>
          <th>কমতি/ঘাটতি<br>R = O−P</th><th>মূল্য ৳<br>S = R×B</th>
          <th rowspan="2">মন্তব্য</th>
        </tr>
      </thead>
      <tbody>
        @forelse($rep['rows'] as $i => $r)
          <tr>
            <td class="c">{{ $i + 1 }}</td><td class="l">{{ $r['item'] }} <span class="u">{{ $r['unit'] }}</span></td><td>{{ $tk($r['price']) }}</td>
            <td>{{ $n($r['c']) }}</td><td>{{ $tk($r['cv']) }}</td>
            <td>{{ $n($r['e']) }}</td><td>{{ $tk($r['ev']) }}</td>
            <td>{{ $n($r['g']) }}</td><td>{{ $tk($r['gv']) }}</td>
            <td class="b">{{ $n($r['i']) }}</td><td>{{ $tk($r['iv']) }}</td>
            <td>{{ $n($r['k']) }}</td><td>{{ $tk($r['kv']) }}</td>
            <td>{{ $n($r['m']) }}</td><td>{{ $tk($r['mv']) }}</td>
            <td>{{ $n($r['ret']) }}</td><td>{{ $tk($r['retv']) }}</td>
            <td class="b">{{ $n($r['o']) }}</td>
            <td>{{ $n($r['p']) }}</td><td>{{ $tk($r['pv']) }}</td>
            <td class="{{ ($r['r'] ?? 0) > 0.0005 ? 'neg' : '' }}">{{ $n($r['r']) }}</td><td class="{{ ($r['rv'] ?? 0) > 0.5 ? 'neg' : '' }}">{{ $tk($r['rv']) }}</td>
            <td></td>
          </tr>
        @empty
          <tr><td colspan="23" class="c" style="padding:14px">{{ __('Nothing moved at this branch on this day.') }}</td></tr>
        @endforelse
      </tbody>
      @if(count($rep['rows']))
      <tfoot><tr class="tot">
        <td colspan="3" class="l">মোট</td>
        <td></td><td>{{ $tk($rep['totals']['cv']) }}</td><td></td><td>{{ $tk($rep['totals']['ev']) }}</td><td></td><td>{{ $tk($rep['totals']['gv']) }}</td>
        <td></td><td>{{ $tk($rep['totals']['iv']) }}</td><td></td><td>{{ $tk($rep['totals']['kv']) }}</td><td></td><td>{{ $tk($rep['totals']['mv']) }}</td>
        <td></td><td>{{ $tk($rep['totals']['retv']) }}</td><td></td><td></td><td>{{ $tk($rep['totals']['pv']) }}</td><td></td><td>{{ $tk($rep['totals']['rv']) }}</td><td></td>
      </tr></tfoot>
      @endif
    </table></div>
    <div class="sig">
      @foreach(['হ্যান্ডিম্যান', 'কাবাব শেফ', 'রুটি শেফ', 'ব্রাঞ্চ ইনচার্জ / ম্যানেজার', 'অপারেশন ম্যানেজার / এ জি এম', 'পরিচালক / ব্রাঞ্চ কো-অর্ডিনেটর'] as $who)
        <div><div class="line"></div><div>{{ $who }}</div><div class="small">স্বাক্ষর ও তারিখ</div></div>
      @endforeach
    </div>
    <div class="foot">K = POS-এ বিক্রি (সফটওয়্যার) · P = দিনের শেষ স্টক গণনা (Stock → Count) · {{ __('Printed') }} {{ now()->format('d/m/Y h:i A') }}</div>
  </section>
@endforeach
@if(! count($reports))<div class="card p-6 text-slate-500">{{ __('No branch had any stock movement of these items on this day.') }}</div>@endif
</div>

<style>
  .rs { border-collapse: collapse; font-size: 10.5px; font-family: 'Hind Siliguri', Inter, sans-serif; }
  .rs th, .rs td { border: 1px solid #334155; padding: 3px 4px; text-align: right; }
  .rs th { background: #f1f5f9; text-align: center; font-weight: 600; line-height: 1.2; }
  .rs td.l { text-align: left; white-space: nowrap; } .rs td.c { text-align: center; } .rs td.b { font-weight: 700; }
  .rs .u { color: #94a3b8; font-size: 9px; } .rs .neg { color: #b91c1c; font-weight: 700; } .rs tr.tot td { font-weight: 700; background: #f8fafc; }
  .sig { display: grid; grid-template-columns: repeat(6, 1fr); gap: 18px; margin-top: 46px; font-size: 11px; text-align: center; font-family: 'Hind Siliguri', sans-serif; }
  .sig .line { border-top: 1px solid #334155; margin-bottom: 4px; } .sig .small { color: #64748b; font-size: 9px; }
  .foot { margin-top: 12px; font-size: 9px; color: #64748b; }
  .sheet-page { padding: 14px; }
  @media print {
    @page { size: A4 landscape; margin: 8mm; }
    body * { visibility: hidden; } #sheet, #sheet * { visibility: visible; } #sheet { position: absolute; inset: 0; }
    .page-break { page-break-after: always; } .print\:hidden { display: none !important; }
  }
</style>
@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>
<script>
function downloadPdf(){
  const el=document.getElementById('sheet');
  el.querySelectorAll('.rs-wrap').forEach(w=>w.classList.remove('overflow-x-auto')); // the whole table on the page
  html2pdf().set({ margin:6, filename:@json($filename), image:{type:'jpeg',quality:0.95}, html2canvas:{scale:2, useCORS:true},
    jsPDF:{unit:'mm', format:'a4', orientation:'landscape'}, pagebreak:{mode:['css'], after:'.page-break'} }).from(el).save();
}
</script>
@endpush
@endsection
