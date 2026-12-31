<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class ShippingRate extends Model
{
    protected $fillable = ['zone_id','amount','free_over_amount','starts_at','ends_at'];
    protected $casts = ['amount'=>'decimal:2','free_over_amount'=>'decimal:2','starts_at'=>'datetime','ends_at'=>'datetime'];
    public function zone(): BelongsTo { return $this->belongsTo(ShippingZone::class, 'zone_id'); }
}
