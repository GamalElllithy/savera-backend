<!DOCTYPE html><html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale()==='ar'?'rtl':'ltr' }}">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>SAVERA — {{ __('admin.login') }}</title><link rel="stylesheet" href="{{ asset('css/savera-admin.css') }}"></head>
<body class="login-body"><main class="login-card"><div class="wordmark">SAVERA</div>
<h1>{{ __('admin.login') }}</h1>
<form method="post" action="{{ route('admin.login') }}">@csrf
<label>{{ __('admin.email') }}<input type="email" name="email" value="{{ old('email') }}" required autocomplete="email"></label>
@error('email')<p class="error" role="alert">{{ $message }}</p>@enderror
<label>{{ __('admin.password') }}<input type="password" name="password" required autocomplete="current-password"></label>
@error('password')<p class="error" role="alert">{{ $message }}</p>@enderror
<label class="check"><input type="checkbox" name="remember" value="1"> {{ __('admin.remember') }}</label>
<button class="primary" type="submit">{{ __('admin.login') }}</button></form>
</main></body></html>
