@extends('admin.layout')@section('title',__('admin.products'))@section('content')
<a class="primary btn" href="{{ route('admin.products.create') }}">{{ __('admin.add') }}</a>
<div class="card"><table><thead><tr><th></th><th>{{ __('admin.products') }}</th><th>{{ __('admin.price') }}</th><th>{{ __('admin.stock') }}</th><th>{{ __('admin.status') }}</th></tr></thead><tbody>
@forelse($products as $p)<tr><td>@if($p->image_url)<img src="{{ $p->image_url }}" alt="" width="44">@endif</td>
<td><a href="{{ route('admin.products.edit',$p) }}">{{ app()->getLocale()==='ar'?$p->name_ar:($p->name_en??$p->name_ar) }}</a></td>
<td class="tnum">{{ $p->variants->first()?->price ?? '—' }}</td><td class="tnum">{{ $p->variants->sum('stock_quantity') }}</td>
<td><span class="pill">{{ $p->status==='active'?__('admin.visible'):__('admin.hidden') }}</span></td></tr>
@empty<tr><td colspan="5" class="empty">{{ __('admin.empty') }}</td></tr>@endforelse</tbody></table>{{ $products->links() }}</div>@endsection
