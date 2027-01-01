<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Owner-scoped wishlist entry (PHASE 05/07). variant_id null means the
 * customer saved the product without choosing a size yet. Product/variant
 * relations include soft-deleted rows so the list can honestly render
 * "no longer available" instead of silently dropping the entry.
 */
class WishlistItem extends Model
{
    protected $fillable = ['user_id', 'product_id', 'variant_id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id')->withTrashed();
    }

    public function isAvailable(): bool
    {
        if ($this->product === null || $this->product->trashed() || ! $this->product->isActive()) {
            return false;
        }
        if ($this->variant_id !== null) {
            return $this->variant !== null
                && ! $this->variant->trashed()
                && $this->variant->status === 'active';
        }

        return true;
    }
}
