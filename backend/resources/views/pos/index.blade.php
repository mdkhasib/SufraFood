@extends('layouts.app')
@section('title', __('POS billing'))
@section('content')
@if(!$shift)
<form method="post" action="{{ route('pos.open') }}" class="card p-6 max-w-md mx-auto text-center space-y-3">@csrf
  <div class="text-4xl">🧾</div><div class="font-semibold text-lg">Open your cashier shift</div>
  @if($branches->count())<select name="location_id" class="inp">@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>@endif
  <div><label class="lbl text-left">Opening cash in drawer ৳</label><input name="opening_cash" type="number" value="3000" class="inp"></div>
  <button class="btn btn-primary w-full justify-center">Open shift</button>
  @if($cfg['offline'])<div class="text-xs text-slate-500">{{ __('Open the shift while the network works. After that the POS keeps selling even if the network or the server goes down.') }}</div>@endif
</form>
@else
<div x-data="pos()" x-init="init()" class="grid lg:grid-cols-5 gap-4">
  <div class="lg:col-span-3">
    @if($cfg['offline'])
    <div class="rounded-xl border p-2.5 mb-3 flex flex-wrap items-center gap-2 text-sm" :class="online ? 'bg-green-50 border-green-200' : 'bg-red-50 border-red-300'">
      <span class="inline-block w-2.5 h-2.5 rounded-full" :class="online ? 'bg-green-500' : 'bg-red-500 animate-pulse'"></span>
      <b x-text="online ? '{{ __('Online') }}' : '{{ __('OFFLINE: bills are saved on this computer') }}'"></b>
      <span class="text-xs text-slate-500" x-show="lastSync" x-text="'· {{ __('last sync') }} '+lastSyncLabel()"></span>
      <span class="text-xs text-slate-500" x-show="!swReady" x-cloak title="{{ __('Over plain http the browser cannot keep the page for reopening. Keep this tab open; bills are still saved.') }}">· {{ __('keep this tab open') }}</span>
      <span class="text-xs text-green-700" x-show="swReady" x-cloak>· {{ __('works offline') }} ✓</span>
      <button class="btn btn-sm ml-auto" :class="mine().length ? 'btn-primary' : 'btn-light'" @click="sync(false)" :disabled="syncing">
        <span x-text="syncing ? '{{ __('Syncing…') }}' : '🔄 {{ __('Sync') }}'"></span> <span x-show="mine().length" class="badge bg-white text-brand-700" x-text="mine().length"></span></button>
    </div>
    <div x-show="syncMsg" x-cloak x-text="syncMsg" class="text-xs rounded px-2 py-1 mb-2" :class="syncErr ? 'bg-red-50 text-red-700' : 'bg-slate-50 text-slate-600'"></div>
    <template x-if="mine().some(o=>o.error)"><div class="rounded-lg bg-red-50 border border-red-200 p-2 mb-3 text-xs text-red-800">
      <b>{{ __('These offline bills could not be synced:') }}</b>
      <template x-for="o in mine().filter(o=>o.error)" :key="o.uuid"><div><span x-text="o.ref"></span> · ৳<span x-text="o.total.toFixed(2)"></span> · <span x-text="o.error"></span></div></template>
      <div class="mt-1">{{ __('They stay safe on this computer. Ask the manager / accounts, then press Sync again.') }}</div></div></template>
    @endif
    @if($cfg['qr'])
    <div class="rounded-xl border border-purple-200 bg-purple-50 p-2.5 mb-3 text-sm" x-show="qrCalls.length || qrOrders.length" x-cloak @click.once="sound=true">
      <button type="button" class="w-full flex items-center gap-2 font-semibold text-purple-900 mb-1" @click="toggle('tables')" :aria-expanded="!min.tables">
        <span x-text="min.tables ? '▸' : '▾'"></span><span>📱 {{ __('Tables') }}</span><span class="badge bg-purple-200 text-purple-900" x-text="qrCalls.length+qrOrders.length"></span>
        <span class="text-xs font-normal text-purple-700" x-show="!sound">· {{ __('tap here to turn the sound on') }}</span></button>
      <div x-show="!min.tables">
      <template x-for="c in qrCalls" :key="'c'+c.id"><div class="flex items-center gap-2 py-1 border-b border-purple-100">
        <b class="w-12" x-text="c.table"></b><span class="flex-1" x-text="c.label+(c.note ? ' · '+c.note : '')+' · '+c.mins+' min'"></span>
        <button x-show="c.status==='OPEN'" class="btn btn-primary btn-sm" @click="qrAnswer(c,'coming')">🏃 {{ __('Coming') }}</button>
        <span x-show="c.status==='COMING'" class="text-xs text-green-700" x-text="'✓ '+(c.by||'')"></span>
        <button class="btn btn-light btn-sm" @click="qrAnswer(c,'done')">✓</button></div></template>
      <template x-for="o in qrOrders" :key="'o'+o.id"><div class="flex items-center gap-2 py-1">
        <b class="w-12" x-text="o.table"></b><span class="flex-1 truncate" x-text="o.items.map(i=>i.qty+'× '+i.name).join(', ')"></span><b x-text="'৳'+Math.round(o.total)"></b>
        <button class="btn btn-light btn-sm" @click="load(o.order)">{{ __('Open bill') }}</button></div></template>
      </div>
    </div>
    @endif
    <div class="flex flex-wrap gap-2 mb-3">
      <button class="btn btn-sm" :class="cat==='' ? 'btn-dark' : 'btn-light'" @click="cat=''">All</button>
      <template x-for="c in cats"><button class="btn btn-sm" :class="cat===c ? 'btn-dark' : 'btn-light'" @click="cat=c" x-text="c"></button></template>
      <input x-model="q" @keydown.enter.prevent="scanAdd()" class="inp !w-44 ml-auto" placeholder="search / scan barcode…">
      <button type="button" class="btn btn-dark btn-sm" onclick="fsToggle()" title="{{ __('Full screen') }}">⛶ <span x-text="fs ? '{{ __('Exit') }}' : '{{ __('Full screen') }}'"></span></button>
    </div>
    <div class="grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-2">
      <template x-for="m in menu.filter(m => (!cat || m.category===cat) && (!q || m.name.toLowerCase().includes(q.toLowerCase())))" :key="m.id">
        <button class="card p-0 overflow-hidden text-left hover:border-brand-500 active:scale-95 transition" @click="add(m)">
          <template x-if="m.img"><img :src="m.img" class="w-full h-20 object-cover bg-slate-100" alt="" loading="lazy" onerror="this.remove()"></template>
          <div class="p-3 pt-2"><div class="font-semibold text-sm" x-text="m.name"></div><div class="text-xs text-slate-400" x-text="m.name_bn"></div>
          <div class="text-brand-700 font-bold mt-1" x-text="'৳'+(+m.sale_price).toFixed(0)"></div></div></button>
      </template>
    </div>
    <div class="card p-3 mt-4" x-show="waiterList().length" x-cloak>
      <button type="button" class="w-full flex items-center gap-2 font-semibold text-sm" @click="toggle('waiter')" :aria-expanded="!min.waiter">
        <span x-text="min.waiter ? '▸' : '▾'"></span><span>🧑‍🍳 {{ __('Waiter orders') }}</span><span class="badge bg-purple-100 text-purple-900" x-text="waiterList().length"></span>
        <span class="badge bg-purple-600 text-white" x-show="waiting()" x-text="waiting()+' {{ __('need KOT') }}'"></span></button>
      <div x-show="!min.waiter" class="mt-2">
        <template x-for="o in waiterList()" :key="'w'+o.id"><button class="btn btn-sm mr-1 mb-1" :class="o.kot_sent===false ? 'bg-purple-100 text-purple-900 ring-2 ring-purple-400' : 'btn-light'" @click="load(o)" x-text="orderLabel(o)"></button></template>
      </div>
    </div>
    <div class="card p-3 mt-4" x-show="kitchenList().length || myOpen().length" x-cloak>
      <button type="button" class="w-full flex items-center gap-2 font-semibold text-sm" @click="toggle('kitchen')" :aria-expanded="!min.kitchen">
        <span x-text="min.kitchen ? '▸' : '▾'"></span><span>🍳 {{ __('Kitchen orders (not paid)') }}</span><span class="badge bg-slate-100 text-slate-700" x-text="kitchenList().length+myOpen().length"></span></button>
      <div x-show="!min.kitchen" class="mt-2">
        <template x-for="o in kitchenList()" :key="'s'+o.id"><button class="btn btn-sm mr-1 mb-1" :class="o.kot_sent===false ? 'bg-purple-100 text-purple-900 ring-2 ring-purple-400' : 'btn-light'" @click="load(o)" x-text="orderLabel(o)"></button></template>
        <template x-for="o in myOpen()" :key="o.lid"><button class="btn btn-sm mr-1 mb-1 bg-amber-100 text-amber-900" @click="loadLocal(o)" x-text="'📴 '+o.ref+' · '+(o.table_name || o.order_type)+' · ৳'+Math.round(o.total)"></button></template>
      </div>
    </div>
    @include('pos._last-sales')
  </div>
  <div class="lg:col-span-2">
    <div class="card p-4 sticky top-16">
      <div class="flex items-center justify-between mb-2"><div class="font-semibold">Order <span x-text="orderNo || 'new'" class="text-slate-400"></span> <span x-show="isLocal()" x-cloak class="badge bg-amber-100 text-amber-800">offline</span> <span x-show="editing" x-cloak class="badge bg-purple-100 text-purple-800">✏️ {{ __('changing') }}</span></div>
        <div class="text-xs text-slate-500">{{ $shift->location->name }} · shift since {{ $shift->opened_at->format('h:i A') }}</div></div>
      <div class="flex gap-1 mb-2 text-xs">
        <template x-for="t in ['DINE_IN','TAKEAWAY','DELIVERY']"><button class="btn btn-sm" :class="type===t ? 'btn-dark' : 'btn-light'" @click="type=t" :disabled="locked()" x-text="t.replace('_',' ')"></button></template>
        <button x-show="cfg.staff_meal" type="button" class="btn btn-sm" :class="type==='STAFF' ? 'bg-amber-600 text-white' : 'btn-light'" @click="type='STAFF'" :disabled="!!orderId">🍽 {{ __('STAFF MEAL') }}</button>
        <select x-show="type==='DINE_IN'" x-model="table" class="inp !py-1 !w-24" :disabled="locked()"><option value="">table</option>@foreach($tables as $t)<option value="{{ $t->id }}">{{ $t->name }}</option>@endforeach</select>
      </div>
      <div x-show="type==='STAFF'" x-cloak class="rounded-lg bg-amber-50 border border-amber-300 p-2 mb-2 space-y-1">
        <div class="flex items-center gap-2"><b class="text-xs">👥 {{ __('Who is eating? Tick everyone sharing this meal.') }}</b></div>
        <input x-model="staffQ" class="inp !py-1" placeholder="{{ __('find a name') }}">
        <div class="max-h-40 overflow-y-auto rounded border border-amber-200 bg-white divide-y">
          <template x-for="p in cfg.staff.filter(p => !staffQ || p.name.toLowerCase().includes(staffQ.toLowerCase()))" :key="p.id">
            <label class="flex items-center gap-2 px-2 py-1 text-xs cursor-pointer">
              <input type="checkbox" :value="String(p.id)" x-model="staffIds">
              <span class="flex-1" x-text="p.name"></span>
              <b x-show="isPicked(p)" :class="shareOf(p)>leftOf(p)+0.009 ? 'text-red-700' : 'text-amber-800'" x-text="'−৳'+shareOf(p).toFixed(2)"></b>
              <span class="text-slate-500 w-20 text-right" x-text="'৳'+leftOf(p)+' {{ __('left') }}'"></span>
            </label>
          </template>
        </div>
        <div class="text-xs" x-show="picked().length"><b x-text="picked().length"></b> {{ __('people') }} · <b x-text="'৳'+(shares()[0] || 0).toFixed(2)"></b> {{ __('each') }}</div>
        <div class="text-[11px] text-amber-800">{{ __('Not a sale: no money is taken. The kitchen gets a ticket and the stock is used.') }}</div>
      </div>
      <div class="flex flex-wrap gap-1 mb-2" x-show="type!=='STAFF'">
        <select x-model="waiter" class="inp !py-1 flex-1 min-w-[9rem]" :disabled="locked()" title="{{ __('Waiter (optional): gets the serve task and the profit share') }}"><option value="">🧑‍🍳 {{ __('waiter (optional)') }}</option>@foreach($waiters as $w)<option value="{{ $w['id'] }}">{{ $w['name'] }}</option>@endforeach</select>
        <template x-if="cfg.referral"><div class="flex-1 min-w-[11rem] relative"><input x-model="ref" @input="refOk=false; if(!ref){ refName=''; refType=''; refErr='' }" @change="refLookup()" @keydown.enter.prevent="refLookup()" class="inp !py-1" :class="refName ? '!border-green-500' : (refErr ? '!border-red-400' : '')" placeholder="🎁 {{ __('referral mobile / scan card') }}" :disabled="locked()">
          <div class="text-[11px] mt-0.5" :class="refErr ? 'text-red-600' : 'text-green-700'" x-show="refName || refErr" x-text="refErr || ('✓ '+refName)"></div></div></template>
      </div>
      <div x-show="cfg.referral && refType && type!=='STAFF'" x-cloak class="grid grid-cols-2 gap-1 mb-2 text-xs">
        <button type="button" class="btn btn-sm justify-center" :class="refMode==='SELF' ? 'bg-brand-600 text-white' : 'btn-light'" @click="refMode='SELF'" :disabled="locked()">👤 {{ __('Member himself') }}</button>
        <button type="button" class="btn btn-sm justify-center" :class="refMode==='GUEST' ? 'bg-sky-600 text-white' : 'btn-light'" @click="refMode='GUEST'" :disabled="locked()">👨‍👩‍👧 {{ __('Friend / family') }}</button>
      </div>
      <input x-show="type!=='STAFF'" x-model="phone" class="inp mb-2 !py-1" :placeholder="type==='DELIVERY' && cfg.delivery ? 'customer phone *' : 'customer phone (optional)'" :disabled="locked()">
      @if($cfg['delivery'])
      <div x-show="type==='DELIVERY'" x-cloak class="rounded-lg bg-brand-50 border border-brand-200 p-2 mb-2 space-y-1">
        <div class="text-xs font-semibold text-brand-800">🛵 {{ __('Home delivery: the manager gives it to a rider') }}</div>
        <input x-model="cust.customer_name" class="inp !py-1" placeholder="{{ __('customer name') }}" :disabled="locked()">
        <textarea x-model="cust.delivery_address" rows="2" class="inp !py-1" placeholder="{{ __('delivery address *') }}" :disabled="locked()"></textarea>
        <div class="flex gap-1"><input x-model="cust.delivery_area" class="inp !py-1" placeholder="{{ __('area') }}" :disabled="locked()"><input x-model="cust.delivery_note" class="inp !py-1" placeholder="{{ __('note') }}" :disabled="locked()"></div>
        <div class="text-[11px] text-brand-800">{{ __('Send KOT now; take the cash when the rider brings it back (Home delivery board), or press Pay if the customer already paid.') }}</div>
      </div>
      @endif
      <div class="divide-y max-h-64 overflow-y-auto">
        <template x-for="(l,i) in lines" :key="l.item_id"><div class="flex items-center gap-2 py-1.5 text-sm">
          <div class="flex-1" x-text="l.name"></div>
          <button class="btn btn-light btn-sm" @click="l.qty>1 ? l.qty-- : lines.splice(i,1)" :disabled="locked()">−</button><b x-text="l.qty"></b><button class="btn btn-light btn-sm" @click="l.qty++" :disabled="locked()">+</button>
          <div class="w-16 text-right" x-text="'৳'+(l.qty*l.price).toFixed(0)"></div></div></template>
        <div x-show="!lines.length" class="text-center text-slate-400 py-6 text-sm">Tap menu items to add</div>
      </div>
      <div x-show="type==='STAFF'" x-cloak class="text-sm mt-3 space-y-2">
        <div class="flex justify-between text-xl font-bold border-t pt-1"><span>{{ __('Staff meal value') }}</span><span x-text="'৳'+sub().toFixed(2)"></span></div>
        <div x-show="shortOnes().length" class="text-xs rounded bg-red-50 text-red-700 px-2 py-1">⛔ {{ __('Not enough allowance left:') }} <span x-text="shortOnes().map(p=>p.name).join(', ')"></span>. {{ __('Add more people to share, or take food off.') }}</div>
        <button type="button" class="btn w-full justify-center bg-amber-600 text-white hover:bg-amber-700" @click="staffMeal()" :disabled="busy || !lines.length || !picked().length || shortOnes().length>0">🍳 {{ __('Send staff meal to kitchen') }}</button>
      </div>
      <div class="text-sm mt-3 space-y-1" x-show="type!=='STAFF'">
        <div class="flex justify-between"><span>Subtotal</span><span x-text="'৳'+sub().toFixed(2)"></span></div>
        <div class="flex justify-between items-center"><span>{{ __('Your discount') }} (max {{ $cfg['discount_limit'] }}%)</span><input type="number" x-model.number="discount" class="inp !w-24 !py-0.5 text-right" :disabled="locked()"></div>
        <div class="flex justify-between text-green-700" x-show="memberDisc()>0" x-cloak><span x-text="(refMode==='SELF' ? '👤 {{ __('Member discount') }}' : '👨‍👩‍👧 {{ __('Member’s guest discount') }}')"></span><span x-text="'-৳'+memberDisc().toFixed(2)"></span></div>
        <div x-show="totalDisc()>0" x-cloak class="flex justify-between text-xs" :class="!locked() && (overCap() || overMine()) ? 'text-red-700 font-semibold' : 'text-slate-500'">
          <span x-text="'{{ __('Total discount') }} '+discPct()+'% · {{ __('company max') }} '+cfg.max_pct+'%'+(cfg.max_amt>0 ? ' / ৳'+cfg.max_amt : '')"></span>
          <span x-text="'৳'+totalDisc().toFixed(2)+' / ৳'+capAmt().toFixed(2)"></span></div>
        <div x-show="overCap() && !locked()" x-cloak class="text-xs rounded bg-red-50 text-red-700 px-2 py-1">⛔ {{ __('Discount is above the company limit. Lower it — nobody can give more.') }}</div>
        <div x-show="overMine() && !locked()" x-cloak class="text-xs rounded bg-red-50 text-red-700 px-2 py-1">⛔ {{ __('Your discount is above your own limit. Ask the manager.') }}</div>
        <label x-show="memberDisc()>0" x-cloak class="flex gap-2 items-start text-xs rounded px-2 py-1.5 border" :class="refOk ? 'bg-green-50 border-green-300 text-green-800' : 'bg-amber-50 border-amber-300 text-amber-900'">
          <input type="checkbox" x-model="refOk" class="mt-0.5">
          <span>{{ __('I checked the member card / mobile') }}: <b x-text="refName || ref"></b> — <b x-text="refMode==='SELF' ? '{{ __('the member is eating') }}' : '{{ __('a friend / family of the member') }}'"></b> · <span x-text="'-৳'+memberDisc().toFixed(2)"></span></span></label>
        <div class="flex justify-between" x-show="cfg.sc>0"><span x-text="'Service '+cfg.sc+'%'"></span><span x-text="'৳'+sc().toFixed(2)"></span></div>
        <div class="flex justify-between"><span x-text="'VAT '+cfg.vat+'%'"></span><span x-text="'৳'+vat().toFixed(2)"></span></div>
        <div class="flex justify-between text-xl font-bold border-t pt-1"><span>Total</span><span x-text="'৳'+total().toFixed(2)"></span></div>
      </div>
      <div class="mt-3 space-y-2" x-show="type!=='STAFF'">
        <template x-for="(p,i) in pays"><div class="flex gap-1">
          <select x-model="p.payment_method_id" class="inp !py-1">@foreach($methods as $m)<option value="{{ $m->id }}" data-type="{{ $m->type }}">{{ $m->name }}</option>@endforeach</select>
          <input type="number" x-model.number="p.amount" class="inp !py-1 !w-28" placeholder="৳"><input x-model="p.reference" class="inp !py-1 !w-28" placeholder="TxID (MFS)"></div></template>
        <div class="flex gap-2 text-xs"><button class="btn btn-light btn-sm" @click="pays.push({payment_method_id:'{{ $methods->first()->id }}',amount:0,reference:''})">+ split payment</button>
          <span class="ml-auto" x-show="change()>0" x-text="'Change ৳'+change().toFixed(2)"></span></div>
      </div>
      <div class="grid grid-cols-2 gap-2 mt-3" x-show="type!=='STAFF'">
        <button x-show="!_server" class="btn btn-dark justify-center" @click="kot()" :disabled="!lines.length || !!orderId || busy">🍳 Send KOT</button>
        <button x-show="_server && _server.kot_sent!==false" x-cloak class="btn btn-dark justify-center" @click="editing ? saveEdit(true) : addMore()" :disabled="busy || !lines.length" x-text="editing ? '🍳 {{ __('Save & send KOT') }}' : '➕ {{ __('Add items → KOT') }}'"></button>
        <button x-show="_server && _server.kot_sent===false" x-cloak class="btn justify-center bg-purple-600 text-white hover:bg-purple-700" @click="waiterKot()" :disabled="busy || !lines.length" x-text="editing ? '🍳 {{ __('Save & send KOT') }}' : '🍳 {{ __('Send waiter’s KOT') }}'"></button>
        <button class="btn btn-green justify-center" @click="payNow()" :disabled="!lines.length || busy">💰 Pay</button>
      </div>
      <div x-show="orderId && !isLocal()" x-cloak class="grid grid-cols-2 gap-2 mt-2">
        <button x-show="!editing" class="btn btn-light btn-sm justify-center col-span-2" @click="editing=true">✏️ {{ __('Change this bill (items, type, table, waiter, referral)') }}</button>
        <button x-show="editing" class="btn btn-primary btn-sm justify-center" @click="saveEdit(false)" :disabled="busy || !lines.length">💾 {{ __('Save changes') }}</button>
        <button x-show="editing" class="btn btn-light btn-sm justify-center" @click="cancelEdit()">{{ __('Cancel') }}</button>
      </div>
      @if($cfg['delivery'])<a href="{{ route('delivery.index') }}" class="btn btn-light btn-sm w-full justify-center mt-2" x-show="online">🛵 {{ __('Home delivery board') }}@if($deliveriesOpen) <span class="badge bg-red-600 text-white">{{ $deliveriesOpen }}</span>@endif</a>@endif
      <div class="grid grid-cols-3 gap-2 mt-2"><button class="btn btn-light btn-sm justify-center" @click="printBill()" :disabled="!orderId" title="Guest bill before payment">🧾 Print bill</button>
        <button class="btn btn-light btn-sm justify-center" @click="printKot(orderId, true)" :disabled="!_server || _server.kot_sent===false" title="{{ __('Print the kitchen ticket again (all items)') }}">🖨 KOT</button>
        <button class="btn btn-light btn-sm justify-center" @click="isLocal() ? dropLocal() : reset()" x-text="isLocal() ? '🗑 Cancel offline order' : 'Clear'"></button></div>
      <div x-show="msg" x-text="msg" class="mt-2 text-sm rounded px-2 py-1" :class="err ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700'"></div>
    </div>
    <form method="post" action="{{ route('pos.close') }}" class="card p-3 mt-3 flex gap-2 items-end" @submit="if(!canClose()){ $event.preventDefault(); return } if(!confirm('Close shift?')) $event.preventDefault()">@csrf
      <div class="flex-1"><label class="lbl">Count cash in drawer to close shift ৳</label><input name="counted_cash" type="number" step="any" class="inp" required></div><button class="btn btn-light">Close shift</button></form>
  </div>
</div>
@push('scripts')
<script src="{{ asset('js/pos-offline.js') }}?v=1"></script>
<script>
function pos(){ const P = window.PosOffline; const firstPm = '{{ $methods->first()->id }}'; return {
  menu: @json($menu), cfg: @json($cfg), methods: @json($methods), tables: @json($tables), serverOpen: @json($open),
  cats: [], cat:'', q:'', lines:[], type:'DINE_IN', table:'', phone:'', discount:0, waiter:'', ref:'', refName:'', refErr:'', refType:'', refMode:'GUEST', refOk:false, editing:false, fs:false, cust:{customer_name:'',delivery_address:'',delivery_area:'',delivery_note:''},
  pays:[{payment_method_id:firstPm, amount:0, reference:''}], orderId:null, orderNo:null, _server:null, busy:false, msg:'', err:false,
  staffIds:[], staffQ:'', min:{},
  online: true, outbox: [], localOpen: [], lastSync: null, syncing:false, syncMsg:'', syncErr:false, swReady:false,
  init(){
    this.cats=[...new Set(this.menu.map(m=>m.category))];
    try{ this.min=JSON.parse(localStorage.getItem('pos_min')||'{}') }catch(e){}
    this.fs=fsOn(); window.addEventListener('fs-change', e=>this.fs=e.detail);
    if(this.cfg.qr){ this.qrLoad(); setInterval(()=>this.qrLoad(), 15000) }   // QR orders + table calls
    if(!this.cfg.offline) return;
    this.outbox=P.load('outbox'); this.localOpen=P.load('open'); this.lastSync=P.get('lastSync');
    P.registerSW().then(ok=>this.swReady=ok);
    this.online = navigator.onLine;
    this.ping().then(()=>{ if(this.online && this.mine().length) this.sync(true) });
    setInterval(()=>this.ping(), 30000);
    setInterval(()=>this.sync(true), this.cfg.sync_minutes*60000);   // auto sync (Company settings → POS, default 10 min)
    window.addEventListener('online', ()=>this.ping());
    window.addEventListener('offline', ()=>{ this.online=false });
  },
  // ---------- QR table orders & calls ----------
  qrCalls:[], qrOrders:[], qrSeen:null, sound:false,
  async qrLoad(){ try{ const r=await fetch('{{ route('calls.feed') }}?location='+this.cfg.location_id,{headers:{Accept:'application/json'}}); if(!r.ok) return; const j=await r.json();
    const ids=new Set([...j.calls.map(c=>'c'+c.id),...j.orders.map(o=>'o'+o.id+'-'+o.items.length)]);
    if(this.qrSeen && [...ids].some(i=>!this.qrSeen.has(i))) this.beep(); this.qrSeen=ids;
    this.qrCalls=j.calls; this.qrOrders=j.orders;
    for(const o of j.orders){ const i=this.serverOpen.findIndex(s=>s.id===o.id); i<0 ? this.serverOpen.push(o.order) : (this.serverOpen[i]=o.order) } }catch(e){} },
  async qrAnswer(c, what){ await fetch('{{ url('/table-calls') }}/'+c.id+'/'+what,{method:'POST',headers:{Accept:'application/json','X-CSRF-TOKEN':this.csrf()}}); this.qrLoad() },
  beep(){ if(!this.sound) return; try{ const a=new (window.AudioContext||window.webkitAudioContext)(); [0,0.25].forEach(t=>{ const o=a.createOscillator(), g=a.createGain(); o.frequency.value=880; o.connect(g); g.connect(a.destination); g.gain.setValueAtTime(.25,a.currentTime+t); o.start(a.currentTime+t); o.stop(a.currentTime+t+.15) }) }catch(e){} },
  // ---------- order lists (minimise is remembered on this computer) ----------
  toggle(k){ this.min={...this.min,[k]:!this.min[k]}; try{ localStorage.setItem('pos_min', JSON.stringify(this.min)) }catch(e){} },
  waiterList(){ return this.serverOpen.filter(o=>o.source==='WAITER') },
  kitchenList(){ return this.serverOpen.filter(o=>o.source!=='WAITER') },
  waiting(){ return this.waiterList().filter(o=>o.kot_sent===false).length },
  orderLabel(o){ return (o.kot_sent===false ? '🧑‍🍳 KOT? ' : '')+(o.pay_claim_method ? '📲 ' : '')+o.number+' · '+(o.table ? o.table.name : o.order_type)+' · ৳'+Math.round(o.total)+(o.pay_claim_method ? ' · paid '+o.pay_claim_method : '') },
  // ---------- staff meal (not a sale) ----------
  picked(){ return this.staffIds.map(id=>this.cfg.staff.find(p=>String(p.id)===String(id))).filter(Boolean) },
  isPicked(p){ return this.staffIds.includes(String(p.id)) },
  leftOf(p){ return Math.max(0, Math.round((p.allowance-p.used)*100)/100) },
  /** equal parts to the paisa, the same way the server splits */
  shares(){ const n=this.picked().length, c=Math.round(this.sub()*100); return this.picked().map((p,i)=>(Math.floor(c/n)+(i<c%n ? 1 : 0))/100) },
  shareOf(p){ const i=this.picked().findIndex(x=>x.id===p.id); return i<0 ? 0 : this.shares()[i] },
  shortOnes(){ const s=this.shares(); return this.picked().filter((p,i)=>s[i]>this.leftOf(p)+0.009) },
  async staffMeal(){ if(!this.picked().length) return this.fail('Choose who is eating.');
    if(this.cfg.offline && !this.online) return this.fail('A staff meal needs the network (the daily allowance is checked on the server).');
    const j=await this.req('{{ route('pos.staff_meal') }}',{staff_ids:this.picked().map(p=>p.id), lines:this.lines.map(l=>({item_id:l.item_id,qty:l.qty}))});
    if(j && j.offline) return this.fail('Server not reachable.');
    if(j && j.order){ for(const p of this.cfg.staff) if(j.used[p.id]!==undefined) p.used=j.used[p.id];
      if(this.cfg.kot_print) this.printKot(j.order.id); const m=j.message; this.reset(); this.type='DINE_IN'; this.err=false; this.msg='✓ '+m; window.dispatchEvent(new Event('pos-sale')) } },
  // ---------- helpers ----------
  mine(){ return this.outbox.filter(o=>o.user_id===this.cfg.user.id) },
  myOpen(){ return this.localOpen.filter(o=>o.user_id===this.cfg.user.id) },
  isLocal(){ return typeof this.orderId==='string' && this.orderId.startsWith('L') },
  lastSyncLabel(){ return this.lastSync ? new Date(this.lastSync).toLocaleTimeString('en-US',{hour:'2-digit',minute:'2-digit'}) : '' },
  csrf(){ return document.querySelector('meta[name=csrf-token]').content },
  async ping(){ const was=this.online; const p=await P.ping('{{ route('pos.ping') }}');
    this.online = !!(p && p.ok);
    if(p && p.csrf) document.querySelector('meta[name=csrf-token]').content=p.csrf;
    if(p && p.login){ this.syncErr=true; this.syncMsg='Your login has expired. Log in again (bills on this computer are safe), then press Sync.' }
    if(!was && this.online && this.mine().length) this.sync(true);   // network is back
    return p },
  locked(){ return !!this.orderId && !this.editing },
  /** a barcode scanner (or typing the exact item code) + Enter adds the item */
  scanAdd(){ const c=(this.q||'').trim().toUpperCase(); if(!c) return; const m=this.menu.find(x=>(x.code||'').toUpperCase()===c) || (this.menu.filter(x=>x.name.toLowerCase().includes(c.toLowerCase())).length===1 ? this.menu.find(x=>x.name.toLowerCase().includes(c.toLowerCase())) : null); if(m){ this.add(m); this.q='' } },
  async refLookup(){ this.refName=''; this.refErr=''; const v=(this.ref||'').trim(); if(!v) return;
    try{ const r=await fetch('{{ route('pos.referral') }}?phone='+encodeURIComponent(v),{headers:{Accept:'application/json'}}); const j=await r.json(); if(r.ok){ this.ref=j.phone; this.refName=j.name+' · '+j.type; this.refType=j.member_type } else { this.refErr=j.message||'Not found'; this.refType='' } }catch(e){ this.refErr='Network' } },
  /** member discount of the bill (the server works it out again when saving) */
  memberDisc(){ if(!this.cfg.referral || !this.refType || !this.ref) return 0; const R=this.cfg.member_rates||[];
    const rate=c=>{ const mine=R.filter(r=>r.type===this.refType && r.mode===this.refMode); return (mine.find(r=>r.cat===c) || mine.find(r=>r.cat===null) || {disc:0}).disc };
    return Math.min(this.capAmt(), Math.round(this.lines.reduce((s,l)=>s+l.qty*l.price*rate(l.cat ?? (this.menu.find(m=>m.id===l.item_id)||{}).category)/100,0)*100)/100) },
  /** company limit for one bill (cashier + member discount together), for everyone */
  capAmt(){ let c=this.sub()*(+this.cfg.max_pct)/100; if(+this.cfg.max_amt>0) c=Math.min(c,+this.cfg.max_amt); return Math.round(c*100)/100 },
  totalDisc(){ return (+this.discount||0)+this.memberDisc() },
  discPct(){ const s=this.sub(); return s>0 ? Math.round(this.totalDisc()/s*1000)/10 : 0 },
  overCap(){ return this.sub()>0 && this.totalDisc() > this.capAmt()+0.009 },
  overMine(){ const s=this.sub(), d=+this.discount||0; return s>0 && d/s*100 > this.cfg.discount_limit+0.001 },
  /** stop before the server: limits, and the cashier must have checked a member discount */
  guard(){ if(!this.locked() && this.overCap()) return this.fail('Discount ৳'+this.totalDisc().toFixed(2)+' is above the company limit of ৳'+this.capAmt().toFixed(2)+'. Lower it.');
    if(!this.locked() && this.overMine()) return this.fail('Your discount is above your limit of '+this.cfg.discount_limit+'%. Ask the manager.');
    if(this.memberDisc()>0 && !this.refOk) return this.fail('Tick “I checked the member card / mobile” first (member discount ৳'+this.memberDisc().toFixed(2)+').');
    return true },
  /** print the kitchen ticket in a hidden frame (new items only, or every item again) */
  printKot(id, all){ if(!id || (typeof id==='string')) return; const f=document.createElement('iframe'); f.style.cssText='position:fixed;right:0;bottom:0;width:0;height:0;border:0';
    f.src='{{ url('/pos/orders') }}/'+id+'/kot-ticket'+(all ? '?all=1' : ''); document.body.appendChild(f); setTimeout(()=>f.remove(), 60000) },
  addMore(){ this.editing=true; this.err=false; this.msg='➕ {{ __('Add the new items, then press “Save & send KOT” — only the new items go to the kitchen.') }}' },
  add(m){ if(this.locked()) return; const l=this.lines.find(x=>x.item_id===m.id); l ? l.qty++ : this.lines.push({item_id:m.id,name:m.name,name_bn:m.name_bn,price:+m.sale_price,qty:1}); },
  sub(){ return this.lines.reduce((s,l)=>s+l.qty*l.price,0) }, net(){ return this.sub()-(+this.discount||0)-this.memberDisc() },
  sc(){ return Math.round(this.net()*this.cfg.sc)/100 }, vat(){ return Math.round((this.net()+this.sc())*this.cfg.vat)/100 },
  total(){ return Math.round((this.net()+this.sc()+this.vat())*100)/100 },
  change(){ return this.pays.reduce((s,p)=>s+(+p.amount||0),0)-this.total() },
  load(o){ this.reset(); this.orderId=o.id; this.orderNo=o.number; this.type=o.order_type; this.discount=Math.round(((+o.discount)-(+o.member_discount||0))*100)/100;
    this.table=o.dining_table_id ? String(o.dining_table_id) : ''; this.waiter=o.waiter_id ? String(o.waiter_id) : ''; this.phone=o.customer_phone||'';
    this.cust={customer_name:o.customer_name||'',delivery_address:o.delivery_address||'',delivery_area:o.delivery_area||'',delivery_note:o.delivery_note||''};
    this.ref=o.referral_phone||''; this.refName=o.referrer ? o.referrer.name : ''; this.refType=o.referrer ? o.referrer.member_type : ''; this.refMode=o.referral_mode||'GUEST'; this.refOk=false; this.editing = o.kot_sent===false;
    // one row per item (a running bill can have the same item more than once)
    const by={}; for(const l of o.lines){ const k=l.item_id; by[k] ? by[k].qty+=(+l.qty) : (by[k]={item_id:k,name:l.item.name,name_bn:l.item.name_bn,price:+l.price,qty:+l.qty}) }
    this.lines=Object.values(by); this.pays[0].amount=+o.total; this._server=o;
    if(o.kot_sent===false){ this.err=false; this.msg='🧑‍🍳 '+(o.waiter ? o.waiter.name : 'Waiter')+' took this order — change it if needed, then press “Save & send KOT”' }
    // the customer already paid from the QR menu (bKash / Nagad): pre-fill it; the cashier checks the TrxID in the merchant app
    if(o.pay_claim_method){ const m=this.methods.find(x=>x.name.toLowerCase().includes(o.pay_claim_method.toLowerCase())); if(m) this.pays[0].payment_method_id=String(m.id); this.pays[0].reference=o.pay_claim_trx||'';
      this.msg='📲 Customer paid by '+o.pay_claim_method+' ৳'+Math.round(+o.pay_claim_amount)+' · TrxID '+o.pay_claim_trx+' — check it in the '+o.pay_claim_method+' app, then press Pay'; this.err=false } },
  loadLocal(o){ this.reset(); this.orderId=o.lid; this.orderNo=o.ref; this.type=o.order_type; this.table=o.dining_table_id||''; this.phone=o.customer_phone||''; this.discount=o.discount;
    this.lines=o.lines.map(l=>({...l})); this.pays[0].amount=o.total },
  reset(){ this.lines=[]; this.orderId=null; this.orderNo=null; this._server=null; this.discount=0; this.table=''; this.phone=''; this.waiter=''; this.ref=''; this.refName=''; this.refErr=''; this.refType=''; this.refMode='GUEST'; this.refOk=false; this.editing=false; this.staffIds=[]; this.staffQ=''; this.cust={customer_name:'',delivery_address:'',delivery_area:'',delivery_note:''}; this.pays=[{payment_method_id:firstPm,amount:0,reference:''}] },
  /** POST to the server; {offline:true} when the network / server cannot be reached. */
  async req(url, body){ this.busy=true; this.msg=''; try{
      let r; try{ r=await fetch(url,{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':this.csrf()},body:JSON.stringify(body)}) }
      catch(e){ this.online=false; return {offline:true} }
      if([502,503,504].includes(r.status)){ this.online=false; return {offline:true} }
      const j=await r.json().catch(()=>({message:'Error '+r.status}));
      if(!r.ok){ this.err=true; this.msg=j.message||'Error'; return null } this.online=true; this.err=false; this.msg=j.message; return j } finally{ this.busy=false } },
  // ---------- selling ----------
  async kot(){
    if(!this.guard()) return;
    if(this.cfg.offline && !this.online) return this.localKot();
    const j=await this.req('{{ route('pos.store') }}',{...(this.type==='DELIVERY' ? this.cust : {}), order_type:this.type,dining_table_id:this.table||null,customer_phone:this.phone,discount:+this.discount||0,waiter_id:this.waiter||null,referral:this.cfg.referral ? (this.ref||'') : undefined,referral_mode:this.refMode,lines:this.lines.map(l=>({item_id:l.item_id,qty:l.qty}))});
    if(j && j.offline) return this.cfg.offline ? this.localKot() : this.fail('Server not reachable.');
    if(j){ this.orderId=j.order.id; this.orderNo=j.order.number; if(!(+this.pays[0].amount)) this.pays[0].amount=+j.order.total; this.serverOpen.push(j.order); this._server=j.order;
      if(this.cfg.kot_print) this.printKot(j.order.id) } },
  /** A waiter took this order in the app: check it, then send it to the kitchen. */
  async waiterKot(){ if(!this._server) return; if(this.editing) return this.saveEdit(true); if(!this.guard()) return;
    const j=await this.req('{{ url('/pos/orders') }}/'+this._server.id+'/kot',{});
    if(j && j.order){ this._server.kot_sent=true; const i=this.serverOpen.findIndex(s=>s.id===j.order.id); if(i>=0) this.serverOpen[i]={...this.serverOpen[i], kot_sent:true}; this.err=false; this.msg='🍳 '+j.message; if(this.cfg.kot_print) this.printKot(j.order.id) } },
  /** save the cashier's changes to an open bill (and send the waiter's KOT) */
  async saveEdit(sendKot){ if(!this.orderId || this.isLocal()) return; if(!this.guard()) return;
    const j=await this.req('{{ url('/pos/orders') }}/'+this.orderId+'/update',{order_type:this.type,dining_table_id:this.table||null,waiter_id:this.waiter||null,customer_phone:this.phone,discount:+this.discount||0,
      ...(this.type==='DELIVERY' ? this.cust : {}), referral:this.cfg.referral ? (this.ref||'') : undefined, referral_mode:this.refMode, send_kot:!!sendKot, lines:this.lines.map(l=>({item_id:l.item_id,qty:l.qty}))});
    if(j && j.order){ const i=this.serverOpen.findIndex(s=>s.id===j.order.id); i>=0 ? (this.serverOpen[i]=j.order) : this.serverOpen.push(j.order); const m=j.message, ok=this.refOk; this.load(j.order); this.refOk=ok; this.editing=false; this.err=false; this.msg='✓ '+m;
      if(this.cfg.kot_print && j.order.kot_sent) this.printKot(j.order.id) } },
  cancelEdit(){ if(this._server){ const o=this._server; this.load(o); this.editing=false; this.msg='' } },
  fail(m){ this.err=true; this.msg=m; return false },
  /** Build the offline bill record from the screen. */
  draft(){
    if(this.type==='DELIVERY') return this.fail('Home delivery needs the network (rider, board). Take it as TAKEAWAY or wait for the network.');
    if(this.ref) return this.fail('A member number (discount + commission) needs the network. Remove it or wait for the network.');
    const sub=this.sub(), d=+this.discount||0;
    if(d>sub) return this.fail('Discount is more than the bill.');
    if(sub>0 && d/sub*100 > this.cfg.discount_limit+0.001) return this.fail('Discount is above your limit of '+this.cfg.discount_limit+'%.');
    const t=this.tables.find(x=>String(x.id)===String(this.table));
    return { lid:'L'+P.uuid(), uuid:P.uuid(), ref:P.nextRef(this.cfg.user.code), user_id:this.cfg.user.id, location_id:this.cfg.location_id,
      order_type:this.type, dining_table_id:this.type==='DINE_IN' ? (this.table||null) : null, table_name:this.type==='DINE_IN' && t ? t.name : null,
      customer_phone:this.phone||null, discount:d, lines:this.lines.map(l=>({item_id:l.item_id,name:l.name,name_bn:l.name_bn,qty:l.qty,price:l.price})),
      subtotal:sub, sc:this.sc(), vat:this.vat(), total:this.total(), vat_pct:this.cfg.vat, sc_pct:this.cfg.sc, created_at:new Date().toISOString() } },
  localKot(){ const o=this.draft(); if(!o) return false;
    this.localOpen.push(o); P.save('open', this.localOpen);
    this.orderId=o.lid; this.orderNo=o.ref; if(!(+this.pays[0].amount)) this.pays[0].amount=o.total;
    P.print(P.kotHtml(o, this.cfg.receipt));
    this.err=false; this.msg='📴 Offline: kitchen ticket printed · '+o.ref; return true },
  async payNow(){
    if(!this.guard()) return;
    if(!this.orderId){ if(this.cfg.offline && !this.online){ if(!this.localKot()) return } else { await this.kot(); if(!this.orderId) return } }
    if(this.pays.length===1 && !+this.pays[0].amount) this.pays[0].amount=this.total();
    if(this.isLocal()) return this.localPay();
    const tend=this.pays.reduce((s,p)=>s+(+p.amount||0),0), chg=this.change();
    const j=await this.req('{{ url('/pos/orders') }}/'+this.orderId+'/pay',{payments:this.pays});
    if(j && j.offline) return this.cfg.offline ? this.localPay(this._server) : this.fail('Server not reachable.');
    if(j){ this.serverOpen=this.serverOpen.filter(o=>o.id!==this.orderId); window.open(j.receipt+'?tendered='+tend,'_blank','width=400,height=650'); const m=this.msg; this.reset(); this.msg=m+(chg>0.009?' · Change ৳'+chg.toFixed(2):''); window.dispatchEvent(new Event('pos-sale')) } },
  /** Take the money with no network: the bill is printed now and synced later. */
  localPay(server){
    let o = this.isLocal() ? this.localOpen.find(x=>x.lid===this.orderId) : null;
    if(!o){ o=this.draft(); if(!o) return }
    if(server){ o.server_order_id=server.id; o.ref=server.number; o.subtotal=+server.subtotal; o.discount=+server.discount; o.sc=+server.service_charge; o.vat=+server.vat; o.total=+server.total; o.created_at=server.created_at }
    const pays=this.pays.filter(p=>+p.amount>0).map(p=>{ const m=this.methods.find(x=>String(x.id)===String(p.payment_method_id)); return {payment_method_id:+p.payment_method_id,name:m?.name,type:m?.type,amount:+p.amount,reference:p.reference||null} });
    const sum=pays.reduce((s,p)=>s+p.amount,0);
    if(sum+0.009 < o.total) return this.fail('Paid ৳'+sum.toFixed(2)+' is less than total ৳'+o.total.toFixed(2)+'.');
    const bad=pays.find(p=>p.type==='MFS' && !p.reference); if(bad) return this.fail('Enter the '+bad.name+' transaction ID.');
    let chg=Math.round((sum-o.total)*100)/100;
    for(const p of pays){ if(chg>0 && p.type==='CASH'){ const take=Math.min(chg,p.amount); p.amount=Math.round((p.amount-take)*100)/100; chg=Math.round((chg-take)*100)/100 } }
    if(chg>0.009) return this.fail('Only cash can be overpaid.');
    const rec={...o, payments:pays.filter(p=>p.amount>0), tendered:sum, paid_at:new Date().toISOString()};
    delete rec.lid;
    this.outbox.push(rec);
    if(!P.save('outbox', this.outbox)){ this.outbox.pop(); return this.fail('This computer’s storage is full: sync before selling more.') }
    this.localOpen=this.localOpen.filter(x=>x.lid!==this.orderId); P.save('open', this.localOpen);
    if(server) this.serverOpen=this.serverOpen.filter(x=>x.id!==server.id);
    P.print(P.receiptHtml(rec, this.cfg.receipt, this.cfg.user.name));
    const change=sum-rec.total; this.reset(); this.err=false;
    this.msg='📴 Paid offline · '+rec.ref+(change>0.009 ? ' · Change ৳'+change.toFixed(2) : '')+' · will sync';
  },
  dropLocal(){ if(!confirm('Cancel this offline order? (it was never sent to the server)')) return;
    this.localOpen=this.localOpen.filter(x=>x.lid!==this.orderId); P.save('open', this.localOpen); this.reset(); this.msg='Offline order cancelled' },
  printBill(){ if(!this.orderId) return;
    if(this.isLocal()){ const o=this.localOpen.find(x=>x.lid===this.orderId); if(o) P.print(P.receiptHtml({...o,payments:[]}, this.cfg.receipt, this.cfg.user.name)); return }
    if(!this.online && this._server){ const s=this._server; return P.print(P.receiptHtml({ref:s.number,order_type:s.order_type,lines:this.lines,subtotal:+s.subtotal,discount:+s.discount,sc:+s.service_charge,vat:+s.vat,vat_pct:this.cfg.vat,total:+s.total,created_at:s.created_at,payments:[]}, this.cfg.receipt, this.cfg.user.name)) }
    window.open('{{ url('/pos/receipt') }}/'+this.orderId,'_blank','width=400,height=650') },
  // ---------- sync ----------
  async sync(auto){
    if(this.syncing) return;
    const list=this.mine();
    if(!list.length){ if(!auto){ this.syncErr=false; this.syncMsg='Nothing to sync: every bill is on the server.'; this.ping() } return }
    this.syncing=true; this.syncErr=false; this.syncMsg='';
    try{
      const p=await this.ping();
      if(!p || !p.ok){ this.syncErr=true; this.syncMsg = p && p.login ? this.syncMsg : 'Still offline: '+list.length+' bill(s) waiting on this computer. Will try again automatically.'; return }
      let r; try{ r=await fetch('{{ route('pos.sync') }}',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':this.csrf()},body:JSON.stringify({orders:list.map(({error,...o})=>o)})}) }
      catch(e){ this.online=false; this.syncErr=true; this.syncMsg='Network dropped during sync. Will try again.'; return }
      if(r.status===401 || r.status===419){ this.syncErr=true; this.syncMsg='Your login has expired. Log in again, then press Sync. Bills are safe on this computer.'; return }
      const j=await r.json().catch(()=>null);
      if(!r.ok || !j){ this.syncErr=true; this.syncMsg=(j && j.message) || ('Sync failed ('+r.status+')'); return }
      const done=new Set(j.results.filter(x=>x.ok).map(x=>x.uuid)), errs={}; j.results.filter(x=>!x.ok).forEach(x=>errs[x.uuid]=x.error);
      this.outbox=this.outbox.filter(o=>!done.has(o.uuid)).map(o=>errs[o.uuid] ? {...o,error:errs[o.uuid]} : o);
      P.save('outbox', this.outbox);
      this.lastSync=new Date().toISOString(); P.set('lastSync', this.lastSync);
      this.syncErr=Object.keys(errs).length>0; this.syncMsg='✓ '+j.message+(auto ? ' (auto)' : ''); window.dispatchEvent(new Event('pos-sale'));
    } finally{ this.syncing=false }
  },
  canClose(){
    if(!this.cfg.offline) return true;
    if(!this.online){ alert('The server is not reachable. Close the shift when the network is back.'); return false }
    if(this.mine().length){ alert('Sync the offline bills first (🔄 Sync), so the cash count matches.'); return false }
    if(this.myOpen().length){ alert('Pay or cancel the open offline orders first.'); return false }
    return true }
} }
</script>
@endpush
@endif
@endsection
