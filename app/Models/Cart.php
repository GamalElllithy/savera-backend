<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Cart extends Model
{
    protected $fillable = [
        'public_id', 'user_id', 'guest_token_hash', 'status',
        'merged_into_cart_id', 'coupon_code', 'expires_at',
    ];

    protected $casts = ['expires_at' => 'datetime'];

    protected $hidden = ['guest_token_hash'];

    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpiredGuestCart(): bool
    {
        return $this->user_id === null
            && $this->expires_at !== null
            && $this->expires_at->isPast();
    }
}
