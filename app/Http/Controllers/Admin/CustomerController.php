<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use App\Models\User; use Illuminate\Support\Facades\DB;
class CustomerController extends Controller {
 public function index(){
  $customers=User::query()->where('role','customer')->leftJoin('orders','orders.user_id','=','users.id')
   ->select('users.*',DB::raw('COUNT(orders.id) as orders_count'),
     DB::raw("COALESCE(SUM(CASE WHEN orders.status!='cancelled' THEN orders.grand_total ELSE 0 END),0) as total_spent"))
   ->groupBy('users.id')->latest('users.created_at')->paginate(20);
  return view('admin.customers',['customers'=>$customers]);
 }
}
