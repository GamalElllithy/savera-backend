<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only payment trail (commerce slice), mirroring
 * OrderStatusHistory. Written by PaymentService inside the same
 * transaction as the status change. Actor ids are admin-side facts and
 * are never exposed by the public API.
 */
class PaymentStatusHistory extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'payment_status_history';

    protected $fillable = [
        'payment_id', 'order_id', 'from_status', 'to_status',
        'actor_user_id', 'source', 'note',
    ];

    protected $casts = ['created_at' => 'datetime'];

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public static function record(
        Payment $payment,
        ?string $from,
        string $to,
        ?int $actorId = null,
        string $source = 'system',
        ?string $note = null,
    ): self {
        return self::query()->create([
            'payment_id' => $payment->id,
            'order_id' => $payment->order_id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => $actorId,
            'source' => $source,
            'note' => $note,
        ]);
    }
}
