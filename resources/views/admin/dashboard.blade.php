@extends('admin.layout')@section('title',__('admin.dashboard'))@section('content')
<section class="today"><h2>{{ __('admin.today') }}</h2><div class="stats">
<div class="stat"><span class="num">{{ $stats['new_orders_today'] }}</span><span class="label">{{ __('admin.new_orders') }}</span></div>
<div class="stat"><span class="num">{{ $stats['unread_messages'] }}</span><span class="label">{{ __('admin.unread') }}</span></div>
<div class="stat"><span class="num">{{ $stats['low_stock'] }}</span><span class="label">{{ __('admin.low_stock') }}</span></div></div></section>
<section class="stats">
<div class="stat"><span class="num">{{ $stats['products'] }}</span><span class="label">{{ __('admin.products') }}</span></div>
<div class="stat"><span class="num">{{ $stats['orders'] }}</span><span class="label">{{ __('admin.orders') }}</span></div>
<div class="stat"><span class="num">{{ number_format((float)$stats['revenue'],2) }}</span><span class="label">{{ __('admin.revenue') }}</span></div></section>
<section class="card"><h2>{{ __('admin.sales_30') }}</h2>
@php $max=max(array_map(fn($d)=>(float)$d['total'],$stats['sales_30d'])?:[0]); @endphp
<svg viewBox="0 0 300 80" role="img" aria-label="{{ __('admin.sales_30') }}" class="chart">
@foreach($stats['sales_30d'] as $i=>$d)<rect x="{{ $i*10 }}" y="{{ $max>0?80-((float)$d['total']/$max*76):78 }}" width="7" height="{{ $max>0?max(2,(float)$d['total']/$max*76):2 }}"><title>{{ $d['date'] }}: {{ $d['total'] }}</title></rect>@endforeach</svg></section>
<section class="card"><h2>{{ __('admin.last_orders') }}</h2>
@forelse($stats['last_orders'] as $o)<p><a href="{{ route('admin.orders.show',$o) }}">{{ $o->order_number }}</a>
<span class="pill">{{ $o->status }}</span> <span class="tnum">{{ $o->grand_total }} {{ $o->currency }}</span></p>
@empty<p class="empty">{{ __('admin.empty') }}</p>@endforelse</section>
@endsection
