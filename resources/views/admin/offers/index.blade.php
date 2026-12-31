@extends('admin.layout')@section('title',__('admin.offers'))@section('content')
<a class="primary btn" href="{{ route('admin.offers.create') }}">{{ __('admin.add') }}</a><div class="card"><table>
<thead><tr><th>{{ __('admin.offers') }}</th><th>Type</th><th>{{ __('admin.status') }}</th></tr></thead><tbody>
@forelse($offers as $o)<tr><td><a href="{{ route('admin.offers.edit',$o) }}">{{ app()->getLocale()==='ar'?$o->name_ar:($o->name_en??$o->name_ar) }}</a></td>
<td>{{ $o->type }}</td><td><span class="pill">{{ $o->status }}</span></td></tr>
@empty<tr><td colspan="3" class="empty">{{ __('admin.empty') }}</td></tr>@endforelse</tbody></table>{{ $offers->links() }}</div>@endsection
