@extends('admin.layout')@section('title',$order->order_number)@section('content')
<div class="card"><p>{{ $order->customer_name }} · {{ $order->customer_phone }} · {{ $order->governorate }}</p>
<p class="tnum">{{ $order->grand_total }} {{ $order->currency }}</p>
@foreach($order->items as $i)<p>{{ $i->product_name_snapshot??'' }} × {{ $i->quantity }} — <span class="tnum">{{ $i->line_total??'' }}</span></p>@endforeach
<form method="post" action="{{ route('admin.orders.status',$order) }}">@csrf @method('PATCH')
<label>{{ __('admin.status') }}<select name="status"><option value="{{ $order->status }}">{{ $order->status }}</option>
@foreach($allowed as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select></label>
@error('status')<p class="error">{{ $message }}</p>@enderror<button class="primary">{{ __('admin.save') }}</button></form></div>@endsection
