<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
class Coupon extends Model
{
    use SoftDeletes;
    protected $fillable = ['code','type','value','min_subtotal','max_discount','starts_at','ends_at','usage_limit','usage_count','per_customer_limit','stackable_with_coupons','status'];
    protected $casts = ['value'=>'decimal:2','min_subtotal'=>'decimal:2','max_discount'=>'decimal:2','stackable_with_coupons'=>'boolean','starts_at'=>'datetime','ends_at'=>'datetime'];
    public function redemptions(): HasMany { return $this->hasMany(CouponRedemption::class); }
    public static function normalizeCode(string $code): string { return strtoupper(trim($code)); }
}
