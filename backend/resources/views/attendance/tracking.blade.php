@extends('layouts.app')
@section('title', __('Live tracking'))
@section('content')
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.css">
<div x-data="track()" x-init="init()">
<div class="card p-3 mb-3 flex flex-wrap items-center gap-2 text-sm">
  <form class="flex items-center gap-2"><select name="location" class="inp !w-56" onchange="this.form.submit()">@foreach($branches as $b)<option value="{{ $b->id }}" @selected($b->id === $loc->id)>{{ $b->name }}</option>@endforeach</select></form>
  <span class="text-slate-500">{{ __('Zone') }}: <b>{{ $loc->radius_m }} m</b> {{ __('for everyone') }} · <b>{{ $loc->floor_radius_m }} m</b> {{ __('waiters / floor') }} · {{ __('alert after') }} <b>{{ $loc->away_minutes }} min</b> {{ __('outside') }}</span>
  @unless($on)<span class="badge bg-red-100 text-red-700">{{ __('Tracking is OFF in Company settings → Attendance') }}</span>@endunless
  <span class="ml-auto text-xs text-slate-500" x-text="'{{ __('refreshed') }} '+refreshed"></span>
</div>
<div class="grid lg:grid-cols-5 gap-4">
  <div class="lg:col-span-3 card p-2"><div id="map" style="height:520px" class="rounded-lg"></div>
    <div class="text-xs text-slate-500 px-1 pt-1">{{ __('Outer circle: branch zone. Inner circle: waiters / floor staff zone. Green = inside, orange = outside, red = supervisor told. Tap a person to see their trail today.') }}</div></div>
  <div class="lg:col-span-2 space-y-3">
    <div class="card overflow-x-auto"><table class="t text-sm">
      <tr><th>{{ __('On duty') }}</th><th class="text-right">{{ __('Distance') }}</th><th>{{ __('Status') }}</th></tr>
      <template x-for="p in board" :key="p.id">
        <tr class="cursor-pointer" :class="sel===p.id ? 'bg-orange-50' : ''" @click="pick(p.id)">
          <td><div class="font-semibold" x-text="p.name"></div><div class="text-xs text-slate-500" x-text="p.position+' · '+(p.seen ? '{{ __('seen') }} '+p.seen : '{{ __('no position yet') }}')"></div></td>
          <td class="text-right whitespace-nowrap" x-text="p.distance!==null ? p.distance+' m' : '—'"></td>
          <td><span class="badge" :class="{'bg-green-100 text-green-800':p.status==='INSIDE','bg-amber-100 text-amber-800':p.status==='AWAY','bg-red-100 text-red-800':p.status==='ALERTED','bg-slate-100 text-slate-600':p.status==='NO_SIGNAL'}"
            x-text="({INSIDE:'{{ __('Inside') }}',AWAY:'{{ __('Out') }} '+p.away_min+' min',ALERTED:'{{ __('Out') }} '+p.away_min+' min · {{ __('told') }}',NO_SIGNAL:'{{ __('No signal') }}'})[p.status]"></span></td>
        </tr>
      </template>
      <tr x-show="!board.length"><td colspan="3" class="text-slate-500">{{ __('Nobody is checked in at this branch now.') }}</td></tr>
    </table></div>
    <div class="card p-3 text-sm" x-show="trail.length" x-cloak>
      <div class="font-semibold mb-1">{{ __('Trail today') }}</div>
      <div class="max-h-48 overflow-y-auto"><template x-for="t in trail.slice().reverse()"><div class="flex justify-between border-b py-0.5"><span x-text="t.t"></span><span :class="t.out ? 'text-orange-700 font-semibold' : ''" x-text="t.d+' m'+(t.out ? ' · {{ __('outside') }}' : '')"></span></div></template></div>
    </div>
    @if($canEdit)
    <form method="post" action="{{ route('tracking.zone', $loc) }}" class="card p-3 space-y-2 text-sm">@csrf
      <div class="font-semibold">⚙ {{ __('Branch zone') }} <span class="text-xs font-normal text-slate-500">{{ __('(tap the map to move the centre)') }}</span></div>
      <div class="grid grid-cols-2 gap-2">
        <div><label class="lbl">{{ __('Latitude') }}</label><input name="lat" x-model="zlat" class="inp"></div>
        <div><label class="lbl">{{ __('Longitude') }}</label><input name="lng" x-model="zlng" class="inp"></div>
        <div><label class="lbl">{{ __('Zone for everyone (m)') }}</label><input type="number" name="radius_m" x-model.number="zr" @input="drawZone()" class="inp"></div>
        <div><label class="lbl">{{ __('Waiters / floor staff (m)') }}</label><input type="number" name="floor_radius_m" x-model.number="zf" @input="drawZone()" class="inp"></div>
        <div><label class="lbl">{{ __('Tell the supervisor after (min outside)') }}</label><input type="number" name="away_minutes" value="{{ $loc->away_minutes }}" class="inp"></div>
      </div>
      <div class="text-xs text-slate-500">{{ __('The zone for everyone is also the check-in distance. 150 feet ≈ 46 m.') }}</div>
      <button class="btn btn-dark btn-sm">{{ __('Save zone') }}</button>
    </form>
    @endif
  </div>
</div>
</div>
@push('scripts')
<script src="https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.9.4/leaflet.min.js"></script>
<script>
function track(){ return {
  board: @json($board), trail: [], sel: @json($focus), refreshed: '', map: null, marks: {}, line: null, zone: [],
  zlat: @json((float) $loc->lat), zlng: @json((float) $loc->lng), zr: @json((int) $loc->radius_m), zf: @json((int) $loc->floor_radius_m),
  init(){
    if (!window.L) return;
    this.map = L.map('map').setView([this.zlat, this.zlng], 18);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {maxZoom: 20, attribution: '© OpenStreetMap'}).addTo(this.map);
    this.drawZone(); this.draw();
    @if($canEdit) this.map.on('click', e => { this.zlat = +e.latlng.lat.toFixed(7); this.zlng = +e.latlng.lng.toFixed(7); this.drawZone() }); @endif
    if (this.sel) this.pick(this.sel);
    this.refreshed = new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
    setInterval(() => this.load(), 30000);
  },
  drawZone(){ if (!this.map) return; this.zone.forEach(z => z.remove());
    this.zone = [L.circle([this.zlat, this.zlng], {radius: this.zr, color: '#ea580c', weight: 2, fillOpacity: .06}).addTo(this.map),
      L.circle([this.zlat, this.zlng], {radius: this.zf, color: '#0284c7', weight: 1, dashArray: '4', fillOpacity: .04}).addTo(this.map),
      L.circleMarker([this.zlat, this.zlng], {radius: 4, color: '#111'}).addTo(this.map)] },
  draw(){ if (!this.map) return;
    Object.values(this.marks).forEach(m => m.remove()); this.marks = {};
    for (const p of this.board) { if (p.lat === null) continue;
      const c = {INSIDE: '#16a34a', AWAY: '#f59e0b', ALERTED: '#dc2626'}[p.status] || '#64748b';
      this.marks[p.id] = L.circleMarker([p.lat, p.lng], {radius: 8, color: c, fillColor: c, fillOpacity: .8}).addTo(this.map).bindTooltip(p.name+' · '+p.distance+' m').on('click', () => this.pick(p.id)) } },
  async load(){ try { const r = await fetch('{{ route('tracking.feed') }}?location={{ $loc->id }}'+(this.sel ? '&user='+this.sel : ''), {headers: {Accept: 'application/json'}}); if (!r.ok) return; const j = await r.json();
      this.board = j.board; if (j.trail) this.trail = j.trail; this.draw(); this.drawTrail(); this.refreshed = new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) } catch (e) {} },
  async pick(id){ this.sel = id; await this.load(); const p = this.board.find(x => x.id === id); if (p && p.lat !== null && this.map) this.map.panTo([p.lat, p.lng]) },
  drawTrail(){ if (!this.map) return; if (this.line) this.line.remove(); if (this.trail.length > 1) this.line = L.polyline(this.trail.map(t => [t.lat, t.lng]), {color: '#7c3aed', weight: 3}).addTo(this.map) },
} }
</script>
@endpush
@endsection
