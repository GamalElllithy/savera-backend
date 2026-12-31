<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use Illuminate\Http\Request;
class LocaleController extends Controller {
    public function update(Request $request){
        $data=$request->validate(['locale'=>['required','in:ar,en']]);
        $request->session()->put('admin_locale',$data['locale']); app()->setLocale($data['locale']);
        return back();
    }
}
