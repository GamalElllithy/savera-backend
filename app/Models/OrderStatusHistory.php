<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only order status trail (PHASE 05). Written by CheckoutService
 * (placement, from_status null) and OrderStateMachine (transitions) inside
 * the same transaction as the status change. Orders placed before this
 * table existed have an empty trail — history is never back-fabricated.
 */
class OrderStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'order_status_history';

    protected $fillable = [
        'order_id', 'from_status', 'to_status', 'actor_user_id', 'note',
    ];

    protected $casts = ['created_at' => 'datetime'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public static function record(Order $order, ?string $from, string $to, ?int $actorId = null, ?string $note = null): self
    {
        return self::query()->create([
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => $actorId,
            'note' => $note,
        ]);
    }
}
