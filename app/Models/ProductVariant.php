<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ProductVariant extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'product_id', 'sku', 'label_ar', 'label_en', 'size_ml', 'price',
        'currency', 'stock_quantity', 'low_stock_threshold', 'status',
    ];

    protected $casts = [
        'price' => 'decimal:2', // string, never float
        'stock_quantity' => 'integer',
        'size_ml' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class, 'variant_id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(StockReservation::class, 'variant_id');
    }

    public function isSellable(): bool
    {
        return $this->status === 'active' && $this->product?->isActive();
    }

    /**
     * Display availability; checkout re-checks under a row lock.
     * $excludeCartId ignores that cart's own hold so a reservation never
     * blocks its owner's checkout.
     */
    public function availableQuantity(?int $excludeCartId = null): int
    {
        $reserved = (int) $this->reservations()
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->when($excludeCartId !== null, fn ($q) => $q->where(
                fn ($inner) => $inner->whereNull('cart_id')->orWhere('cart_id', '!=', $excludeCartId)
            ))
            ->sum('quantity');

        return max(0, $this->stock_quantity - $reserved);
    }
}
