<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale()==='ar'?'rtl':'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><meta name="robots" content="noindex,nofollow"><title>SAVERA — @yield('title')</title>
<link rel="stylesheet" href="{{ asset('css/savera-admin.css') }}"></head>
<body>
<aside class="sidebar" id="drawer"><div class="wordmark">SAVERA</div><nav aria-label="Admin">
@foreach(['dashboard','products.index','offers.index','orders.index','messages.index','customers.index','settings.index'] as $r)
<a href="{{ route('admin.'.$r) }}" @class(['active'=>request()->routeIs('admin.'.explode('.',$r)[0].'*')])>{{ __('admin.'.explode('.',$r)[0]) }}</a>
@endforeach</nav>
<form method="post" action="{{ route('admin.locale') }}">@csrf
<button name="locale" value="{{ app()->getLocale()==='ar'?'en':'ar' }}" class="ghost">{{ app()->getLocale()==='ar'?'EN':'عربي' }}</button></form>
<form method="post" action="{{ route('admin.logout') }}">@csrf<button class="ghost">{{ __('admin.logout') }}</button></form>
</aside>
<main class="main"><header class="topbar"><h1>@yield('title')</h1>
<form method="get" class="topbar-search" action="{{ route('admin.products.index') }}"><input type="search" name="q" placeholder="{{ __('admin.search') }}" aria-label="{{ __('admin.search') }}"></form>
<span class="avatar" aria-hidden="true">{{ mb_substr(auth()->user()->name??'S',0,1) }}</span></header>
@if(session('toast'))<div class="toast" role="status">{{ session('toast') }}</div>@endif
@yield('content')</main>
<nav class="bottombar" aria-label="Admin mobile">
<a href="{{ route('admin.dashboard') }}">{{ __('admin.dashboard') }}</a>
<a href="{{ route('admin.products.index') }}">{{ __('admin.products') }}</a>
<a href="{{ route('admin.orders.index') }}">{{ __('admin.orders') }}</a>
<a href="{{ route('admin.messages.index') }}">{{ __('admin.messages') }}</a>
<button type="button" id="drawerBtn" aria-expanded="false" aria-controls="drawer" aria-label="القائمة">☰</button></nav>
<script src="{{ asset('js/savera-admin.js') }}" defer></script></body></html>
