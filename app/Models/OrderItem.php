<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
class OrderItem extends Model
{
    protected $fillable = ['order_id','variant_id','product_name_snapshot','variant_label_snapshot','sku_snapshot','unit_price','quantity','line_subtotal','line_discount','tax_amount','line_total'];
    protected $casts = ['unit_price'=>'decimal:2','line_subtotal'=>'decimal:2','line_discount'=>'decimal:2','tax_amount'=>'decimal:2','line_total'=>'decimal:2','quantity'=>'integer'];
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'variant_id')->withTrashed(); }
}
