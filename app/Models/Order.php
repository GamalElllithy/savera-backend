<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
class Order extends Model
{
    protected $fillable = ['public_id','order_number','user_id','customer_name','customer_phone','customer_email','address_text','governorate','status','payment_status','payment_method','delivery_method','subtotal','discount_total','tax_amount','tax_mode','tax_rate_snapshot','shipping_amount','shipping_status','grand_total','currency','idempotency_key','idempotency_scope','idempotency_payload_hash','cart_id','consent_text_version','consented_at','placed_at'];
    protected $casts = ['subtotal'=>'decimal:2','discount_total'=>'decimal:2','tax_amount'=>'decimal:2','tax_rate_snapshot'=>'decimal:4','shipping_amount'=>'decimal:2','grand_total'=>'decimal:2','consented_at'=>'datetime','placed_at'=>'datetime'];
    protected $hidden = ['idempotency_key','idempotency_scope','idempotency_payload_hash'];
    public function items(): HasMany { return $this->hasMany(OrderItem::class); }
    public function adjustments(): HasMany { return $this->hasMany(OrderAdjustment::class); }
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    public function statusHistory(): HasMany { return $this->hasMany(OrderStatusHistory::class)->orderBy('created_at')->orderBy('id'); }
    public function payments(): HasMany { return $this->hasMany(Payment::class)->orderBy('created_at')->orderBy('id'); }
    public function paymentStatusHistory(): HasMany { return $this->hasMany(PaymentStatusHistory::class)->orderBy('created_at')->orderBy('id'); }
}
