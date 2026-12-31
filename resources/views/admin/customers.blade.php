@extends('admin.layout')@section('title',__('admin.customers'))@section('content')
<div class="card"><table><thead><tr><th>الاسم</th><th>البريد</th><th>{{ __('admin.orders') }}</th><th>{{ __('admin.revenue') }}</th></tr></thead><tbody>
@forelse($customers as $c)<tr><td>{{ $c->name }}</td><td>{{ $c->email }}</td><td class="tnum">{{ $c->orders_count }}</td>
<td class="tnum">{{ number_format((float)$c->total_spent,2) }}</td></tr>
@empty<tr><td colspan="4" class="empty">{{ __('admin.empty') }}</td></tr>@endforelse</tbody></table>{{ $customers->links() }}</div>@endsection
