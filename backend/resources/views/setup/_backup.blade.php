{{-- Company settings → Backup server (saved by SetupController::saveBackup) --}}
@php($B = \App\Services\SalesBackup::class)
@php($S = \App\Support\Features::class)
<div class="sm:col-span-2 space-y-4" x-data="{mode: '{{ $S::setting('backup.mode', 'OFF') }}'}">
  @if(\App\Support\DemoDb::active())<div class="text-sm rounded-lg bg-amber-50 border border-amber-200 p-3">{{ __('You are in the demo data. The backup works only with the production data.') }}</div>@endif
  <div class="grid sm:grid-cols-3 gap-2">
    @foreach(['OFF' => ['Not used', 'One server only.'], 'MAIN' => ['This is the main server', 'It sells, and sends its sales to the backup server.'], 'BACKUP' => ['This is the backup server', 'It receives the sales and keeps them safe.']] as $k => $t)
    <label class="rounded-xl border-2 p-3 cursor-pointer" :class="mode==='{{ $k }}' ? 'border-brand-500 bg-brand-50' : 'border-slate-200'"><input type="radio" name="backup__mode" value="{{ $k }}" x-model="mode"> <b class="text-sm">{{ __($t[0]) }}</b><div class="text-xs text-slate-500">{{ __($t[1]) }}</div></label>
    @endforeach
  </div>
  <div x-show="mode==='MAIN'" x-cloak class="space-y-3">
    <div><label class="lbl" for="backup_url">{{ __('Backup server address') }}</label><input id="backup_url" type="text" inputmode="url" name="backup_url" value="{{ old('backup_url', $S::setting('backup.url')) }}" class="inp" placeholder="https://backup.example.com">
      <div class="text-xs text-slate-500 mt-1">{{ __('The address of the other server, or the whole endpoint it shows. The backup icon appears under the POS as soon as this is set.') }}</div></div>
    <div><label class="lbl" for="backup_key">{{ __('Key from the backup server') }}</label><input id="backup_key" type="password" autocomplete="new-password" name="backup_key" class="inp" placeholder="{{ $B::hasSendKey() ? '•••••••• '.__('saved. Paste a new one to change it.') : 'sbk_…' }}"></div>
    <button class="btn btn-dark btn-sm" name="backup_do" value="test">🔌 {{ __('Save and test the connection') }}</button>
  </div>
  <div x-show="mode==='BACKUP'" x-cloak class="space-y-3">
    <div><label class="lbl">{{ __('Endpoint: put this in the main server’s Company settings') }}</label><div class="rounded-lg bg-slate-50 border p-2"><code class="select-all break-all text-sm">{{ $B::endpoint() }}</code></div></div>
    @if($key = session('backup_new_key'))
    <div class="rounded-lg border-2 border-amber-400 p-3"><b class="text-sm">{{ __('Copy this key now. It is shown only once.') }}</b><div class="mt-1"><code class="select-all break-all text-sm">{{ $key }}</code></div><div class="text-xs text-slate-500 mt-1">{{ __('Paste it on the main server: Company settings → Backup server → Key.') }}</div></div>
    @elseif($S::setting('backup.receive_hash'))
    <div class="text-sm text-green-700">✓ {{ __('A key is in use. Making a new one stops the old one at once.') }}</div>
    @endif
    <div class="flex flex-wrap gap-2"><button class="btn btn-dark btn-sm" name="backup_do" value="key" @if($S::setting('backup.receive_hash')) onclick="return confirm('{{ __('Make a new key? The main server cannot send until you paste the new key there.') }}')" @endif>🔑 {{ $S::setting('backup.receive_hash') ? __('Make a new key') : __('Save and make the key') }}</button>
      @if($B::mode() === 'BACKUP')<a href="{{ route('backup.index') }}" class="btn btn-light btn-sm">☁️ {{ __('Open the received sales') }}</a>@endif</div>
  </div>
</div>
