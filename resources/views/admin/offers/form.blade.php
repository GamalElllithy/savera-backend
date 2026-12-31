@extends('admin.layout')@section('title',__('admin.offers'))@section('content')
<form method="post" class="card form" data-dirty action="{{ $offer->exists?route('admin.offers.update',$offer):route('admin.offers.store') }}">@csrf
@if($offer->exists)@method('PUT')@endif
<label>الكود<input name="code" value="{{ old('code',$offer->code) }}" required></label>
<label>الاسم بالعربي<input name="name_ar" value="{{ old('name_ar',$offer->name_ar) }}" required></label>
<label>Name (EN)<input name="name_en" value="{{ old('name_en',$offer->name_en) }}"></label>
<label>النوع — آلية واحدة بس<select name="type" id="offerType">
<option value="percentage" @selected($offer->type==='percentage')>نسبة %</option>
<option value="bundle_fixed_price" @selected($offer->type==='bundle_fixed_price')>باندل بسعر ثابت</option>
<option value="buy_x_get_y_free" @selected($offer->type==='buy_x_get_y_free')>هدية (اشتري وخد)</option>
<option value="second_half_price" @selected($offer->type==='second_half_price')>التاني بنص السعر</option></select></label>
<label>تعريف العرض (JSON)<textarea name="config_json" id="configJson" rows="4">{{ old('config_json',json_encode($offer->config??[],JSON_UNESCAPED_UNICODE)) }}</textarea>
<small>percentage: {"percent":"10","eligible_variant_ids":[1]} · bundle: {"variant_id":1,"quantity":2,"bundle_price":"…"} · gift: {"buy":2,"get":1,"eligible_variant_ids":[1]}</small></label>
@error('config')<p class="error">{{ $message }}</p>@enderror
<label>الأولوية<input type="number" name="priority" value="{{ old('priority',$offer->priority??10) }}" required></label>
<label>{{ __('admin.status') }}<select name="status"><option value="active" @selected($offer->status==='active')>شغال</option>
<option value="disabled" @selected($offer->status!=='active')>واقف</option></select></label>
<label>من<input type="datetime-local" name="starts_at" value="{{ old('starts_at',$offer->starts_at?->format('Y-m-d\TH:i')) }}"></label>
<label>إلى<input type="datetime-local" name="ends_at" value="{{ old('ends_at',$offer->ends_at?->format('Y-m-d\TH:i')) }}"></label>
<div class="sticky-save"><button class="primary">{{ __('admin.save') }}</button></div></form>
<script>document.querySelector('form[data-dirty]').addEventListener('submit',function(){var c=document.createElement('input');c.type='hidden';c.name='config';try{c.value=JSON.stringify(JSON.parse(document.getElementById('configJson').value||'{}'))}catch(e){c.value='{}'}this.appendChild(c)});</script>
@endsection
