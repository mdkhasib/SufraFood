@extends('layouts.app')
@section('title', $person->name.' · '.__('cards & website'))
@section('content')
<div class="grid lg:grid-cols-3 gap-4">
  <form method="post" action="{{ route('people.web.save', $person) }}" enctype="multipart/form-data" class="card p-5 lg:col-span-2">
    @csrf
    <div class="text-sm text-slate-500 mb-3">{{ $person->employee_code }} · {{ $person->position ?: $person->role?->name }} · {{ $person->location?->name }}</div>
    <div class="grid sm:grid-cols-2 gap-4">
      <div><label class="lbl">{{ __('Second title') }}</label><input name="title_2" class="inp" value="{{ old('title_2', $p->title_2) }}" placeholder="Executive Director"></div>
      <div><label class="lbl">{{ __('Brand') }}</label><select name="brand_id" class="inp"><option value="">{{ __('The brand of their branch') }}</option>@foreach($brands as $k=>$v)<option value="{{ $k }}" @selected(old('brand_id', $p->brand_id)==$k)>{{ $v }}</option>@endforeach</select></div>
      <div><label class="lbl">{{ __('Work phone') }}</label><input name="work_phone" class="inp" value="{{ old('work_phone', $p->work_phone) }}" placeholder="01712345678"></div>
      <div><label class="lbl">WhatsApp</label><input name="whatsapp" class="inp" value="{{ old('whatsapp', $p->whatsapp) }}" placeholder="01712345678"></div>
      <div><label class="lbl">{{ __('Work email') }}</label><input name="work_email" class="inp" value="{{ old('work_email', $p->work_email) }}"></div>
      <div><label class="lbl">{{ __('Blood group') }}</label><select name="blood_group" class="inp"><option value="">—</option>@foreach(\App\Models\UserProfile::BLOOD as $b)<option @selected(old('blood_group', $p->blood_group)===$b)>{{ $b }}</option>@endforeach</select></div>
      <div class="sm:col-span-2 flex items-center gap-3">
        <div class="h-20 w-20 shrink-0 rounded-full border bg-slate-50 grid place-items-center overflow-hidden">@if($portraitUrl)<img src="{{ $portraitUrl }}" class="h-full w-full object-cover" alt="">@else<span class="text-2xl text-slate-300">📷</span>@endif</div>
        <div class="text-xs space-y-1"><input type="file" name="portrait" accept="image/png,image/jpeg" class="text-sm">
          <div class="text-slate-400">{{ __('Portrait for cards and the website: JPG or PNG, at least 600 x 600. Not the face-attendance photo.') }}</div>
          @if($p->portrait)<label class="flex items-center gap-1 text-red-600"><input type="checkbox" name="portrait__remove" value="1"> {{ __('Remove photo') }}</label>@endif</div>
      </div>
      <label class="flex items-center gap-2 sm:col-span-2"><input type="checkbox" name="digital_card" value="1" @checked($p->digital_card)> {{ __('Digital visiting card is on') }} <span class="text-xs text-slate-400">{{ $digitalUrl }}</span></label>
    </div>
    <hr class="my-4">
    @if(auth()->user()->hasPerm('site.publish'))
    <div class="grid sm:grid-cols-2 gap-4">
      <label class="flex items-center gap-2 sm:col-span-2"><input type="checkbox" name="show_on_website" value="1" @checked($p->show_on_website)> <b>{{ __('Show on the public website') }}</b></label>
      <div><label class="lbl">{{ __('Group on the website') }}</label><select name="web_group" class="inp"><option value="">—</option>@foreach(\App\Models\UserProfile::GROUPS as $k=>$v)<option value="{{ $k }}" @selected(old('web_group', $p->web_group)===$k)>{{ __($v) }}</option>@endforeach</select></div>
      <div><label class="lbl">{{ __('Order (small first)') }}</label><input type="number" name="sort" class="inp" value="{{ old('sort', $p->sort) }}"></div>
      <div class="sm:col-span-2"><label class="lbl">{{ __('Short profile') }}</label><textarea name="bio" rows="3" class="inp">{{ old('bio', $p->bio) }}</textarea></div>
      <div class="sm:col-span-2"><label class="lbl">{{ __('Short profile (বাংলা)') }}</label><textarea name="bio_bn" rows="3" class="inp">{{ old('bio_bn', $p->bio_bn) }}</textarea></div>
    </div>
    @else
      <input type="hidden" name="bio" value="{{ $p->bio }}"><input type="hidden" name="bio_bn" value="{{ $p->bio_bn }}">
      <div class="text-xs text-slate-400">{{ __('Who appears on the public website is chosen by someone with that permission.') }}</div>
    @endif
    <button class="btn btn-primary mt-4">{{ __('Save') }}</button>
  </form>

  <div class="space-y-4">
    @if(auth()->user()->hasPerm('cards.manage'))
    <div class="card p-4">
      <form method="post" action="{{ route('people.cards.issue', $person) }}" class="flex gap-2">
        @csrf
        <select name="type" class="inp">@foreach(\App\Models\IdCard::TYPES as $k=>$v)<option value="{{ $k }}">{{ __($v) }}</option>@endforeach</select>
        <button class="btn btn-primary whitespace-nowrap">{{ __('Issue card') }}</button>
      </form>
    </div>
    @foreach($cards as $c)
      <div class="card p-4">
        <div class="flex items-center justify-between text-sm"><b>{{ __(\App\Models\IdCard::TYPES[$c->type]) }}</b>{!! \App\Support\Ui::badge($c->state()) !!}</div>
        <div class="text-xs text-slate-500">{{ $c->issued_at->format('d M Y') }} → {{ $c->valid_until?->format('d M Y') }} @if($c->cancel_reason) · {{ $c->cancel_reason }} @endif</div>
        @if($c->state()==='ACTIVE')
          <div class="grid grid-cols-2 gap-2 mt-2">
            <img src="{{ route('cards.preview', [$c, 'front']) }}" class="w-full border rounded-lg" alt="front">
            <img src="{{ route('cards.preview', [$c, 'back']) }}" class="w-full border rounded-lg" alt="back">
          </div>
          <div class="flex gap-2 mt-2">
            <a href="{{ route('cards.pdf', $c) }}" class="btn btn-light btn-sm">PDF</a>
            <form method="post" action="{{ route('cards.cancel', $c) }}" onsubmit="return confirm('{{ __('Cancel this card? Its QR code will say not valid.') }}')">@csrf<button class="btn btn-light btn-sm text-red-600">{{ __('Cancel card') }}</button></form>
          </div>
        @endif
      </div>
    @endforeach
    @endif
  </div>
</div>
@endsection
