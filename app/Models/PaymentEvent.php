<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class PaymentEvent extends Model
{
    public $timestamps = false;
    protected $fillable = ['provider','provider_event_id','order_id','event_type','signature_valid','payload_hash','processed_at','result','created_at'];
    protected $casts = ['signature_valid'=>'boolean','processed_at'=>'datetime','created_at'=>'datetime'];
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
}
