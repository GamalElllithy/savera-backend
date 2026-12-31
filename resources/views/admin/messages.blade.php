@extends('admin.layout')@section('title',__('admin.messages'))@section('content')
@forelse($messages as $m)<article class="card"><strong>{{ $m->name }}</strong> <span>{{ $m->email }} {{ $m->phone }}</span>
<p>{{ $m->body }}</p>@unless($m->read_at)<form method="post" action="{{ route('admin.messages.read',$m) }}">@csrf @method('PATCH')
<button class="ghost">اتقرت</button></form>@endunless</article>
@empty<p class="empty card">{{ __('admin.empty') }}</p>@endforelse{{ $messages->links() }}@endsection
