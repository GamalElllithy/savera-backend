<?php
namespace App\Http\Controllers\Admin;
use App\Exceptions\SaveraApiException; use App\Http\Controllers\Controller;
use App\Models\Order; use App\Services\OrderStateMachine; use Illuminate\Http\Request;
/** List/detail/status only. Order logic itself is deferred (owner) — untouched. */
class OrderController extends Controller {
 public function index(Request $r){ $q=Order::query()->latest();
  if($s=$r->string('status')->value()) $q->where('status',$s);
  return view('admin.orders.index',['orders'=>$q->paginate(20)]); }
 public function show(Order $order){ $order->load('items');
  return view('admin.orders.show',['order'=>$order,'allowed'=>OrderStateMachine::TRANSITIONS[$order->status]??[]]); }
 public function updateStatus(Request $r,Order $order,OrderStateMachine $machine){
  $data=$r->validate(['status'=>['required','string']],['status.required'=>'اختار الحالة.']);
  try{ $machine->transition($order,$data['status'],$r->user()->id); }
  catch(SaveraApiException $e){ return back()->withErrors(['status'=>$e->getMessage()]); }
  return back()->with('toast',__('admin.saved'));
 }
}
