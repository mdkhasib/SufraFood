@extends('layouts.app')
@section('title', __('Approval flows'))
@section('content')
@php($A = \App\Services\ApprovalService::class)
@php($flowJs = $rules->map(fn($r) => ['id' => $r->id, 'name' => $r->name, 'request_type' => $r->request_type, 'category_id' => $r->category_id, 'location_id' => $r->location_id, 'min_amount' => (float) $r->min_amount, 'max_amount' => $r->max_amount !== null ? (float) $r->max_amount : null, 'sla_minutes' => $r->sla_minutes, 'close_by' => $r->close_by ?? '', 'close_value' => $r->close_value, 'active' => $r->active, 'levels' => array_map(fn($l) => ['by' => $l['by'] ?? 'role', 'value' => $l['value'] ?? null, 'kind' => $l['kind'] ?? 'APPROVE', 'label' => $l['label'] ?? '', 'min_amount' => $l['min_amount'] ?? null], $r->levels ?? [])])->values())
<div x-data="flows()" class="space-y-5">
  <div class="card p-4 text-sm text-slate-600 flex flex-wrap items-center gap-3">
    <div class="flex-1 min-w-[260px]">{{ __('A flow decides who approves a request, in which order, whether accounts pays an advance first (e.g. the repair shop asks for money), and who finally closes it when the work is done. The most specific flow wins: a category flow before the type flow, a branch flow before “all branches”, then the amount range. No flow = approved straight away.') }}</div>
    <button type="button" class="btn btn-primary" @click="edit(null)">+ {{ __('New flow') }}</button>
    <a href="#categories" class="btn btn-light">{{ __('Request categories') }}</a>
  </div>

  {{-- the flows, grouped by request type --}}
  @foreach($A::TYPE_LABELS as $type => $tLabel)
    @php($list = $rules->where('request_type', $type))
    <div class="card overflow-hidden">
      <div class="px-4 py-2.5 border-b flex items-center gap-2 bg-slate-50">
        <div class="font-semibold">{{ __($tLabel) }}</div>
        <span class="text-xs text-slate-400">{{ $list->count() ? $list->count().' '.__('flow(s)') : __('no flow · approved straight away') }}</span>
        <button type="button" class="ml-auto btn btn-light btn-sm" @click="edit(null, '{{ $type }}')">+ {{ __('flow') }}</button>
      </div>
      @foreach($list as $rule)
        <div class="px-4 py-3 border-b last:border-0 flex flex-wrap items-center gap-2 {{ $rule->active ? '' : 'opacity-50' }}">
          <div class="w-56 shrink-0">
            <div class="font-semibold text-sm">{{ $rule->name ?: __('Flow').' #'.$rule->id }}</div>
            <div class="text-xs text-slate-500">{{ $rule->category?->name ?? __('any category') }} · {{ $rule->location?->name ?? __('all branches') }} · ৳{{ number_format($rule->min_amount) }}–{{ $rule->max_amount ? number_format($rule->max_amount) : '∞' }}</div>
          </div>
          <div class="flex flex-wrap items-center gap-1 flex-1 text-xs">
            <span class="badge bg-slate-100 text-slate-600">📝 {{ __('Request') }}</span>
            @foreach($rule->levels ?? [] as $i => $lv)
              <span class="text-slate-300">→</span>
              <span class="badge {{ ($lv['kind'] ?? '') === 'ADVANCE' ? 'bg-amber-100 text-amber-800' : 'bg-blue-50 text-blue-800' }}">{{ ($lv['kind'] ?? '') === 'ADVANCE' ? '💸' : '✓' }} {{ $lv['label'] ?? '' ?: $A::whoLabel($lv['by'] ?? 'role', $lv['value'] ?? null, $roles->all(), $users->all()) }}@if(!empty($lv['min_amount'])) <span class="opacity-70">≥৳{{ number_format($lv['min_amount']) }}</span>@endif</span>
            @endforeach
            <span class="text-slate-300">→</span><span class="badge bg-slate-100 text-slate-600">⚙ {{ __('Work') }}</span>
            <span class="text-slate-300">→</span>
            <span class="badge {{ $rule->close_by ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-500' }}">🔒 {{ $rule->close_by ? __('Closed by').' '.$A::whoLabel($rule->close_by, $rule->close_value, $roles->all(), $users->all()) : __('Closes by itself') }}</span>
            @if($rule->sla_minutes)<span class="text-slate-400 ml-1">⏱ {{ $rule->sla_minutes }} min/step</span>@endif
          </div>
          <div class="flex gap-1">
            <button type="button" class="btn btn-light btn-sm" @click="edit({{ $rule->id }})">✎ {{ __('Edit') }}</button>
            <form method="post" action="{{ route('setup.rules.delete', $rule) }}" onsubmit="return confirm('{{ __('Delete this flow?') }}')">@csrf @method('DELETE')<button class="btn btn-light btn-sm text-red-600">✕</button></form>
          </div>
        </div>
      @endforeach
    </div>
  @endforeach

  {{-- editor --}}
  <div x-show="open" x-cloak class="fixed inset-0 z-50 bg-black/40 flex items-start justify-center overflow-y-auto p-4" @keydown.escape.window="open=false">
    <form method="post" action="{{ route('setup.rules.save') }}" class="card p-5 w-full max-w-3xl mt-8" @click.outside="open=false">@csrf
      <input type="hidden" name="id" :value="f.id">
      <div class="flex items-center mb-3"><div class="font-semibold text-lg" x-text="f.id ? '{{ __('Edit flow') }}' : '{{ __('New flow') }}'"></div><button type="button" class="ml-auto btn btn-light btn-sm" @click="open=false">✕</button></div>
      <div class="grid sm:grid-cols-3 gap-3">
        <div class="sm:col-span-3"><label class="lbl">{{ __('Flow name') }}</label><input name="name" x-model="f.name" class="inp" placeholder="{{ __('e.g. Repair above ৳5,000') }}"></div>
        <div><label class="lbl">{{ __('Request type') }}</label><select name="request_type" class="inp" x-model="f.request_type">@foreach($A::TYPE_LABELS as $k => $v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select></div>
        <div><label class="lbl">{{ __('Category (optional)') }}</label><select name="category_id" class="inp" x-model="f.category_id"><option value="">{{ __('Any category') }}</option><template x-for="c in cats.filter(c=>c.base_type===f.request_type)" :key="c.id"><option :value="c.id" x-text="c.name" :selected="String(c.id)===String(f.category_id)"></option></template></select></div>
        <div><label class="lbl">{{ __('Branch / location') }}</label><select name="location_id" class="inp" x-model="f.location_id"><option value="">{{ __('All') }}</option>@foreach($locations as $id => $n)<option value="{{ $id }}">{{ $n }}</option>@endforeach</select></div>
        <div><label class="lbl">{{ __('From ৳') }}</label><input name="min_amount" type="number" step="any" class="inp" x-model="f.min_amount"></div>
        <div><label class="lbl">{{ __('Up to ৳ (blank = no limit)') }}</label><input name="max_amount" type="number" step="any" class="inp" x-model="f.max_amount"></div>
        <div><label class="lbl">{{ __('Remind after (minutes per step)') }}</label><input name="sla_minutes" type="number" class="inp" x-model="f.sla_minutes"></div>
      </div>

      <div class="mt-4 font-semibold text-sm">{{ __('Steps, in order') }}</div>
      <div class="text-xs text-slate-500 mb-2">{{ __('Approve = someone approves or rejects. Advance = accounts pays the advance the requester asked for (skipped when nobody asked). A step whose person is the requester is skipped; “only from ৳” skips a step for small amounts.') }}</div>
      <template x-for="(lv,i) in f.levels" :key="i">
        <div class="rounded-lg border p-3 mb-2 grid sm:grid-cols-12 gap-2 items-end" :class="lv.kind==='ADVANCE' ? 'bg-amber-50 border-amber-200' : 'bg-white'">
          <div class="sm:col-span-1 text-center font-bold text-slate-400" x-text="i+1"></div>
          <div class="sm:col-span-2"><label class="lbl">{{ __('Kind') }}</label><select class="inp" :name="'levels['+i+'][kind]'" x-model="lv.kind"><option value="APPROVE">✓ {{ __('Approve') }}</option><option value="ADVANCE">💸 {{ __('Pay advance') }}</option></select></div>
          <div class="sm:col-span-3"><label class="lbl">{{ __('Who') }}</label><select class="inp" :name="'levels['+i+'][by]'" x-model="lv.by">@foreach($A::BY as $k => $v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select></div>
          <div class="sm:col-span-3" x-show="lv.by==='role'"><label class="lbl">{{ __('Role') }}</label><select class="inp" :name="'levels['+i+'][role]'" x-model="lv.value">@foreach($roles as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
          <div class="sm:col-span-3" x-show="lv.by==='user'"><label class="lbl">{{ __('Person') }}</label><select class="inp" :name="'levels['+i+'][user]'" x-model="lv.value">@foreach($users as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
          <div class="sm:col-span-3" x-show="lv.by!=='role' && lv.by!=='user'"></div>
          <div class="sm:col-span-3 flex gap-1 justify-end">
            <button type="button" class="btn btn-light btn-sm" @click="move(i,-1)" :disabled="i===0">↑</button>
            <button type="button" class="btn btn-light btn-sm" @click="move(i,1)" :disabled="i===f.levels.length-1">↓</button>
            <button type="button" class="btn btn-light btn-sm text-red-600" @click="f.levels.splice(i,1)">✕</button>
          </div>
          <div class="sm:col-span-1"></div>
          <div class="sm:col-span-5"><label class="lbl">{{ __('Step name (optional)') }}</label><input class="inp" :name="'levels['+i+'][label]'" x-model="lv.label" placeholder="{{ __('e.g. Ops manager check') }}"></div>
          <div class="sm:col-span-3" x-show="lv.kind==='APPROVE'"><label class="lbl">{{ __('Only from ৳') }}</label><input type="number" step="any" class="inp" :name="'levels['+i+'][min_amount]'" x-model="lv.min_amount"></div>
        </div>
      </template>
      <div class="flex gap-2"><button type="button" class="btn btn-light btn-sm" @click="f.levels.push({by:'role',value:firstRole,kind:'APPROVE',label:'',min_amount:null})">+ {{ __('Approve step') }}</button>
        <button type="button" class="btn btn-light btn-sm" @click="f.levels.push({by:'role',value:'accounts_manager',kind:'ADVANCE',label:'{{ __('Pay advance') }}',min_amount:null})">+ 💸 {{ __('Advance step') }}</button></div>

      <div class="mt-4 rounded-lg border border-green-200 bg-green-50 p-3 grid sm:grid-cols-3 gap-2">
        <div class="sm:col-span-3 font-semibold text-sm">🔒 {{ __('Final step: who closes it when the work is done') }}</div>
        <div><select name="close_by" class="inp" x-model="f.close_by">@foreach($A::CLOSE_BY as $k => $v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select></div>
        <div x-show="f.close_by==='role'"><select name="close_role" class="inp" x-model="f.close_value">@foreach($roles as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
        <div x-show="f.close_by==='user'"><select name="close_user" class="inp" x-model="f.close_value">@foreach($users as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
        <div class="sm:col-span-3 text-xs text-slate-600">{{ __('Requests only. The closer confirms the work, enters the final cost, and the advance is settled against it.') }}</div>
      </div>
      <label class="flex items-center gap-2 text-sm mt-3"><input type="hidden" name="active" value="0"><input type="checkbox" name="active" value="1" x-model="f.active"> {{ __('Flow is in use') }}</label>
      <div class="mt-4 flex gap-2"><button class="btn btn-primary">{{ __('Save flow') }}</button><button type="button" class="btn btn-light" @click="open=false">{{ __('Cancel') }}</button></div>
    </form>
  </div>

  {{-- categories --}}
  <div class="card p-4" id="categories">
    <div class="font-semibold">{{ __('Request categories') }}</div>
    <div class="text-xs text-slate-500 mb-3">{{ __('Your own kinds of request under a type — e.g. “AC repair”, “Generator service”, “Vehicle” under Repair. Each can have its own flow, and you choose whether the requester may ask for an advance.') }}</div>
    <div class="overflow-x-auto"><table class="t text-sm mb-3">
      <tr><th>{{ __('Category') }}</th><th>{{ __('Type') }}</th><th>{{ __('Advance') }}</th><th>{{ __('In use') }}</th><th></th></tr>
      @foreach($categories as $c)
        <tr class="{{ $c->active ? '' : 'opacity-50' }}"><td class="font-medium">{{ $c->name }} <span class="text-xs text-slate-400">{{ $c->name_bn }}</span></td><td>{{ __($A::TYPE_LABELS[$c->base_type] ?? $c->base_type) }}</td><td>{{ $c->allow_advance ? '💸 '.__('allowed') : '—' }}</td><td>{{ $c->active ? '✓' : '—' }}</td>
          <td><form method="post" action="{{ route('setup.categories.toggle', $c) }}">@csrf<button class="btn btn-light btn-sm">{{ $c->active ? __('Turn off') : __('Turn on') }}</button></form></td></tr>
      @endforeach
    </table></div>
    <form method="post" action="{{ route('setup.categories.save') }}" class="grid sm:grid-cols-5 gap-2 items-end">@csrf
      <div><label class="lbl">{{ __('Type') }}</label><select name="base_type" class="inp">@foreach(config('groupops.requisition_types') as $k => $v)<option value="{{ $k }}">{{ __($v[0]) }}</option>@endforeach</select></div>
      <div><label class="lbl">{{ __('Name') }}</label><input name="name" class="inp" required placeholder="{{ __('e.g. AC repair') }}"></div>
      <div><label class="lbl">{{ __('Name (বাংলা)') }}</label><input name="name_bn" class="inp"></div>
      <label class="flex items-center gap-2 text-sm pb-2"><input type="checkbox" name="allow_advance" value="1"> {{ __('Advance may be asked') }}</label>
      <button class="btn btn-dark">+ {{ __('Add category') }}</button>
    </form>
  </div>
</div>
@push('scripts')
<script>
function flows(){ const all=@json($flowJs); return {
  open:false, cats:@json($categories->where('active', true)->values()), firstRole:@json($roles->keys()->first()),
  f:{},
  blank(type){ return {id:'',name:'',request_type:type||'REPAIR',category_id:'',location_id:'',min_amount:0,max_amount:'',sla_minutes:'',close_by:'',close_value:'',active:true,levels:[{by:'location_manager',value:null,kind:'APPROVE',label:'',min_amount:null}]} },
  edit(id, type){ const r=all.find(x=>x.id===id); this.f = r ? JSON.parse(JSON.stringify({...r, category_id:r.category_id||'', location_id:r.location_id||'', max_amount:r.max_amount??'', sla_minutes:r.sla_minutes||''})) : this.blank(type); this.open=true },
  move(i,d){ const l=this.f.levels; const j=i+d; if(j<0||j>=l.length) return; [l[i],l[j]]=[l[j],l[i]] } } }
</script>
@endpush
@endsection
