<?php
namespace App\Http\Controllers\Admin;
use App\Http\Controllers\Controller; use App\Models\ContactMessage;
class MessageController extends Controller {
 public function index(){ return view('admin.messages',['messages'=>ContactMessage::query()->latest()->paginate(20)]); }
 public function markRead(ContactMessage $message){ $message->update(['read_at'=>now()]); return back(); }
}
