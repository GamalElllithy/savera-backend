@extends('admin.layout')@section('title',__('admin.settings'))@section('content')
<form method="post" action="{{ route('admin.settings.update') }}" class="card form" data-dirty>@csrf @method('PUT')
<label>واتساب البراند @if(!$settings['brand_whatsapp_number'])<span class="pill warn">{{ __('admin.missing_client') }}</span>@endif
<input name="brand_whatsapp_number" value="{{ $settings['brand_whatsapp_number'] }}"></label>
<label>نسبة الضريبة (كسر عشري) @if($settings['tax_rate']===null)<span class="pill warn">{{ __('admin.missing_client') }}</span>@endif
<input type="number" step="0.0001" min="0" max="1" name="tax_rate" value="{{ $settings['tax_rate'] }}"></label>
<label>الأسعار شاملة الضريبة؟<select name="prices_include_tax"><option value="">— {{ __('admin.missing_client') }} —</option>
<option value="1" @selected($settings['prices_include_tax']===true)>أيوه</option>
<option value="0" @selected($settings['prices_include_tax']===false)>لأ</option></select></label>
<label>ملحوظة صلاحية العروض<input name="offers_valid_until_note" value="{{ $settings['offers_valid_until_note'] }}"></label>
<label>منطقة شحن جديدة<input name="zone_name"></label>
<label>المحافظات (افصل بفاصلة — من غيرها المنطقة مش هتتحسب في الشحن)<input name="zone_governorates" placeholder="القاهرة,الجيزة"></label>
<label>حالة المنطقة<select name="zone_status"><option value="active">شغالة</option><option value="disabled">واقفة</option></select></label>
<label>سعر الشحن<input type="number" step="0.01" min="0" name="zone_rate"></label>
<div class="sticky-save"><button class="primary">{{ __('admin.save') }}</button></div></form>
<section class="card"><h2>الشحن</h2>@forelse($zones as $z)<p>{{ $z->name_ar }} —
<span class="tnum">{{ $z->rates->first()?->amount ?? __('admin.missing_client') }}</span> · {{ $z->status }} · {{ implode('، ',$z->governorates??[]) ?: __('admin.missing_client') }}</p>
@empty<p class="empty">{{ __('admin.empty') }} — {{ __('admin.missing_client') }}</p>@endforelse</section>
<section class="card"><h2>حقوق الصور</h2>
@forelse($rights as $r)<p>{{ $r->asset }} · {{ $r->source??'—' }} · {{ $r->license??__('admin.missing_client') }}
<span class="pill">{{ $r->status }}</span></p>
@empty<p class="empty">{{ __('admin.empty') }}</p>@endforelse
<form method="post" action="{{ route('admin.settings.image-rights.store') }}" class="form">@csrf
<label>الصورة<input name="asset" required></label><label>المصدر<input name="source"></label>
<label>الترخيص<input name="license"></label><label>الإسناد<input name="attribution"></label>
<label>{{ __('admin.status') }}<select name="status"><option value="unconfirmed">غير مؤكد</option>
<option value="licensed">مرخص</option><option value="replace">يتبدل</option></select></label>
<button class="primary">{{ __('admin.add') }}</button></form></section>@endsection
