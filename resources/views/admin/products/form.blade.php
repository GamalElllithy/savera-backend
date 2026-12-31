@extends('admin.layout')@section('title',__('admin.products'))@section('content')
@php $v=$product->variants->first()??null; $canPrice=auth()->user()?->role==='admin'; @endphp
<form method="post" enctype="multipart/form-data" class="card form" data-dirty
 action="{{ $product->exists?route('admin.products.update',$product):route('admin.products.store') }}">@csrf
@if($product->exists)@method('PUT')@endif
<label>الاسم بالعربي<input name="name_ar" value="{{ old('name_ar',$product->name_ar) }}" required></label>@error('name_ar')<p class="error">{{ $message }}</p>@enderror
<label>Name (EN)<input name="name_en" value="{{ old('name_en',$product->name_en) }}"></label>
<label>الوصف بالعربي<textarea name="description_ar">{{ old('description_ar',$product->description_ar) }}</textarea></label>
<label>Description (EN)<textarea name="description_en">{{ old('description_en',$product->description_en) }}</textarea></label>
<label>{{ __('admin.status') }}<select name="status">
<option value="active" @selected($product->status==='active')>{{ __('admin.visible') }}</option>
<option value="disabled" @selected($product->status==='disabled')>{{ __('admin.hidden') }}</option>
<option value="draft" @selected($product->status==='draft')>Draft</option></select></label>
<label class="drop">الصورة<input type="file" name="image" accept="image/*" id="imageInput">
<img id="imagePreview" alt="" @if($product->image_url)src="{{ $product->image_url }}"@endif></label>
<label>الحجم بالعربي<input name="variant_label_ar" value="{{ old('variant_label_ar',$v?->label_ar) }}" required></label>
<label>Size (EN)<input name="variant_label_en" value="{{ old('variant_label_en',$v?->label_en) }}"></label>
<label>SKU<input name="sku" value="{{ old('sku',$v?->sku) }}" required></label>
<label>ml<input type="number" name="size_ml" value="{{ old('size_ml',$v?->size_ml) }}"></label>
<label>{{ __('admin.price') }}<input type="number" step="0.01" min="0" name="price" id="price" value="{{ old('price',$v?->price) }}" @disabled(!$canPrice)>@unless($canPrice)<small>السعر للإدارة بس — المنتج الجديد بيتحفظ Draft لحد ما الإدارة تسعّره.</small>@endunless</label>@error('price')<p class="error">{{ $message }}</p>@enderror
<label>{{ __('admin.compare') }}<input type="number" step="0.01" min="0" name="compare_at_price" id="compare" value="{{ old('compare_at_price',$v?->compare_at_price) }}" @disabled(!$canPrice)>
<small id="discountPreview" aria-live="polite"></small></label>@error('compare_at_price')<p class="error">{{ $message }}</p>@enderror
<label>{{ __('admin.stock') }}<input type="number" min="0" name="stock_quantity" value="{{ old('stock_quantity',$v?->stock_quantity??0) }}" required></label>
<label>تنبيه قرب النفاد<input type="number" min="0" name="low_stock_threshold" value="{{ old('low_stock_threshold',$v?->low_stock_threshold) }}"></label>
<div class="sticky-save"><button class="primary">{{ __('admin.save') }}</button></div></form>
@if($product->exists)<form method="post" action="{{ route('admin.products.destroy',$product) }}" class="card form">@csrf @method('DELETE')
<label>اكتب اسم المنتج للحذف<input name="confirm_name" required></label>@error('confirm_name')<p class="error">{{ $message }}</p>@enderror
<button class="danger">حذف</button></form>@endif @endsection
