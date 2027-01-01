<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One payment attempt against an order (commerce slice). Created only by
 * PaymentService through a registered driver (cod|manual today — no real
 * gateway, no keys). Amount is the order's final grand_total snapshot at
 * intent time; if the total later changes, marking paid is refused until
 * a fresh intent matches it. metadata is redacted driver data only.
 * idempotency_key is unique per provider — (provider, idempotency_key),
 * migration 000013 — never globally across providers.
 */
class Payment extends Model
{
    public const STATUSES = ['pending', 'paid', 'failed', 'cancelled', 'refunded'];

    protected $fillable = [
        'order_id', 'provider', 'method', 'status', 'amount', 'currency',
        'provider_reference', 'idempotency_key', 'metadata',
        'paid_at', 'failed_at',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'metadata' => 'array',
        'paid_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    protected $hidden = ['idempotency_key', 'metadata'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function statusHistory(): HasMany
    {
        return $this->hasMany(PaymentStatusHistory::class)
            ->orderBy('created_at')->orderBy('id');
    }
}
