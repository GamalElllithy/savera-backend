@extends('admin.layout')@section('title',__('admin.orders'))@section('content')
<div class="card"><table><thead><tr><th>#</th><th>العميل</th><th>الإجمالي</th><th>{{ __('admin.status') }}</th></tr></thead><tbody>
@forelse($orders as $o)<tr><td><a href="{{ route('admin.orders.show',$o) }}">{{ $o->order_number }}</a></td>
<td>{{ $o->customer_name }}</td><td class="tnum">{{ $o->grand_total }} {{ $o->currency }}</td>
<td><span class="pill">{{ $o->status }}</span></td></tr>
@empty<tr><td colspan="4" class="empty">{{ __('admin.empty') }}</td></tr>@endforelse</tbody></table>{{ $orders->links() }}</div>@endsection
