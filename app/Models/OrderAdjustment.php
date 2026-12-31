<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class OrderAdjustment extends Model
{
    protected $fillable = ['order_id','kind','offer_id','coupon_id','label_snapshot','amount','details'];
    protected $casts = ['amount'=>'decimal:2','details'=>'array'];
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
}
