<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class StockReservation extends Model
{
    protected $fillable = ['variant_id','cart_id','order_id','quantity','status','expires_at'];
    protected $casts = ['quantity'=>'integer','expires_at'=>'datetime'];
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'variant_id'); }
}
