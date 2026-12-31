<?php
namespace App\Http\Middleware;
use Closure; use Illuminate\Http\Request;
/** Only admin|staff enter the studio; customers never do, even logged in. */
class EnsureSaveraAdmin {
    public function handle(Request $request, Closure $next) {
        $user=$request->user();
        if(!$user) return redirect()->route('admin.login');
        if(!in_array($user->role??'customer',['admin','staff'],true)) abort(403,'المنطقة دي للإدارة بس.');
        if($locale=$request->session()->get('admin_locale')) app()->setLocale($locale);
        return $next($request);
    }
}
