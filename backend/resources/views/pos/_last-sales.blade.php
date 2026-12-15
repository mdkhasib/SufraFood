{{-- The last 5 finished bills. With a backup server in Company settings, the icon sends every bill not sent yet. $list = false: the icon only. --}}
@php($list = $list ?? true)
<div x-data="lastSales()" x-init="load()" @pos-sale.window="load()" @if(!$list) x-show="backup" x-cloak @endif class="card p-3 mt-4">
  <div class="flex flex-wrap items-center gap-2">
    <span class="font-semibold text-sm">{{ $list ? '🧾 '.__('Last 5 sales') : __('Sales backup') }}</span>
    <span class="text-xs text-slate-500" x-show="backup" x-cloak x-text="waiting ? waiting+' {{ __('bill(s) not backed up yet') }}' : '✓ {{ __('all bills sent') }}'"></span>
    <button type="button" x-show="backup" x-cloak class="btn btn-sm ml-auto" :class="waiting ? 'btn-primary' : 'btn-light'" @click="send()" :disabled="busy" title="{{ __('Send all sales to the backup server') }}">
      <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 18a4.5 4.5 0 0 1-.5-8.97A6 6 0 0 1 18 8.5a4.5 4.5 0 0 1 0 9.5"/><path d="M12 20v-8m-3 3 3-3 3 3"/></svg>
      <span x-text="busy ? '{{ __('Sending…') }}' : '{{ __('Send backup') }}'"></span></button>
  </div>
  <div x-show="msg" x-cloak x-text="msg" role="status" class="text-xs rounded px-2 py-1 mt-2" :class="err ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700'"></div>
  @if($list)
  <div class="divide-y mt-1">
    <template x-for="s in sales" :key="s.id"><div class="flex flex-wrap items-center gap-x-2 gap-y-1 py-1.5 text-sm">
      <b x-text="s.number"></b><span class="text-xs text-slate-500 flex-1 min-w-0" x-text="s.at+' · '+s.type"></span>
      <span x-show="s.status!=='PAID'" class="badge bg-slate-100 text-slate-700" x-text="s.status==='VOID' ? '{{ __('cancelled') }}' : '{{ __('staff meal') }}'"></span>
      <b :class="s.status==='PAID' ? '' : 'text-slate-400'" x-text="'৳'+s.total.toFixed(2)"></b>
      <span x-show="backup" class="text-xs sm:w-20 text-right" :class="s.sent ? 'text-green-700' : 'text-amber-700'" x-text="s.sent ? '✓ {{ __('backed up') }}' : '{{ __('waiting') }}'"></span>
      <a x-show="s.receipt" :href="s.receipt" target="_blank" class="btn btn-light btn-sm" title="{{ __('Print bill') }}">🧾</a></div></template>
    <div x-show="!sales.length" class="text-xs text-slate-400 py-2">{{ __('No sale yet.') }}</div>
  </div>
  @endif
</div>
@push('scripts')
<script>
function lastSales(){ return { backup:false, waiting:0, sales:[], busy:false, msg:'', err:false,
  async load(){ try{ const r=await fetch('{{ route('pos.recent') }}',{headers:{Accept:'application/json'}}); if(!r.ok) return; const j=await r.json(); this.backup=j.backup; this.waiting=j.waiting; this.sales=j.sales }catch(e){} },
  async send(){ if(this.busy) return; this.busy=true; this.msg=''; this.err=false; let sent=0;
    try{ for(;;){
        const r=await fetch('{{ route('pos.backup') }}',{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content}});
        const j=await r.json().catch(()=>({}));
        if(!r.ok){ this.err=true; this.msg=(sent ? sent+' {{ __('bill(s) sent') }}. ' : '')+(r.status===419 || r.status===401 ? '{{ __('Your login has expired. Log in again.') }}' : (j.message || 'Error '+r.status)); break }
        sent+=j.sent; this.waiting=j.left;
        if(!j.sent || !j.left){ this.msg=sent ? '✓ '+sent+' {{ __('bill(s) sent to the backup server') }}' : '✓ {{ __('Nothing new: every bill is on the backup server.') }}'; break }
        this.msg=sent+' {{ __('bill(s) sent') }} · '+j.left+' {{ __('left') }}…' } }
    catch(e){ this.err=true; this.msg='{{ __('No network. The bills are safe here; try again later.') }}' }
    this.busy=false; this.load() } } }
</script>
@endpush
