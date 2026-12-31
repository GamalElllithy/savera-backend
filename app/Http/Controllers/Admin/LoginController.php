<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth; use Illuminate\Validation\ValidationException;
class LoginController extends Controller {
    public function create(){ return view('admin.auth.login'); }
    public function store(Request $request){
        $data=$request->validate([
            'email'=>['required','email','max:190'],
            'password'=>['required','string'],
            'remember'=>['sometimes','boolean'],
        ],[
            'email.required'=>'اكتب البريد الإلكتروني.','email.email'=>'البريد الإلكتروني مش مكتوب صح.',
            'password.required'=>'اكتب كلمة السر.',
        ]);
        if(!Auth::attempt(['email'=>$data['email'],'password'=>$data['password']],(bool)($data['remember']??false))){
            throw ValidationException::withMessages(['email'=>'بيانات الدخول مش صح. راجع البريد وكلمة السر.']);
        }
        if(!in_array($request->user()->role??'customer',['admin','staff'],true)){
            Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken();
            throw ValidationException::withMessages(['email'=>'الحساب ده مش حساب إدارة.']);
        }
        $request->session()->regenerate();
        return redirect()->intended(route('admin.dashboard'));
    }
    public function destroy(Request $request){
        Auth::logout(); $request->session()->invalidate(); $request->session()->regenerateToken();
        return redirect()->route('admin.login');
    }
}
