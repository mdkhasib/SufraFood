{{-- month picker or from–to dates; $month, $from, $to come from the controller --}}
<div><label class="lbl">{{ __('Month') }}</label><input type="month" name="month" value="{{ $month }}" class="inp !w-44" @change="$el.form.from.value='';$el.form.to.value='';$el.form.submit()"></div>
<div class="text-xs text-slate-400 pb-2.5">{{ __('or') }}</div>
<div><label class="lbl">{{ __('From') }}</label><input type="date" name="from" value="{{ $month ? '' : $from->toDateString() }}" class="inp"></div>
<div><label class="lbl">{{ __('To') }}</label><input type="date" name="to" value="{{ $month ? '' : $to->toDateString() }}" class="inp"></div>
