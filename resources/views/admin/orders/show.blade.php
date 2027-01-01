@extends('admin.layout')@section('title',$order->order_number)@section('content')
<div class="card"><p>{{ $order->customer_name }} · <a href="tel:{{ $order->customer_phone }}">{{ $order->customer_phone }}</a>@if($order->customer_email) · {{ $order->customer_email }}@endif</p>
<p>{{ $order->governorate }}@if($order->address_text) — {{ $order->address_text }}@endif</p>
<p>{{ __('admin.status') }}: {{ $order->status }} · {{ $order->payment_status }}@if($order->shipping_status) · {{ $order->shipping_status }}@endif
@if($order->placed_at) · <span class="tnum">{{ $order->placed_at->format('Y-m-d H:i') }}</span>@endif</p>
@foreach($order->items as $i)<p>{{ $i->product_name_snapshot??'' }} × {{ $i->quantity }} — <span class="tnum">{{ $i->line_total??'' }}</span></p>@endforeach
<p class="tnum">{{ $order->subtotal }} − {{ $order->discount_total }} + {{ $order->tax_amount }} + {{ $order->shipping_amount ?? '—' }} = {{ $order->grand_total }} {{ $order->currency }}</p>
<form method="post" action="{{ route('admin.orders.status',$order) }}">@csrf @method('PATCH')
<label>{{ __('admin.status') }}<select name="status">
@foreach($allowed as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select></label>
@error('status')<p class="error">{{ $message }}</p>@enderror<button class="primary">{{ __('admin.save') }}</button></form></div>@endsection
