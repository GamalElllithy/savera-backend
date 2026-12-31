<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;
/** Append-only. DB triggers/permissions enforce this too (spec \u00a74.4). */
class StockMovement extends Model
{
    public $timestamps = false;
    protected $fillable = ['variant_id','delta','reason','order_id','actor_user_id','note','created_at'];
    protected $casts = ['delta'=>'integer','created_at'=>'datetime'];
    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('stock_movements is append-only; write a correction movement.'));
        static::deleting(fn () => throw new LogicException('stock_movements is append-only; write a correction movement.'));
    }
    public function variant(): BelongsTo { return $this->belongsTo(ProductVariant::class, 'variant_id')->withTrashed(); }
}
