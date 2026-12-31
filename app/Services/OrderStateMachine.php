<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Order;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Allowed order transitions (spec §6.3). Server/admin only — no client
 * endpoint reaches this (AC-PAY-04). Cancelling after stock deduction
 * returns the quantity with a stock movement.
 */
class OrderStateMachine
{
    public const TRANSITIONS = [
        'pending_confirmation' => ['confirmed', 'cancelled'],
        'confirmed' => ['preparing', 'cancelled'],
        'preparing' => ['shipped'],
        'shipped' => ['delivered'],
        'delivered' => [],
        'cancelled' => [],
    ];

    public function transition(Order $order, string $to, ?int $actorId = null): Order
    {
        $allowed = self::TRANSITIONS[$order->status] ?? [];
        if (! in_array($to, $allowed, true)) {
            throw new SaveraApiException(
                'INVALID_ORDER_TRANSITION',
                'الانتقال ده لحالة الطلب مش مسموح.',
                422,
                ['from' => $order->status, 'to' => $to, 'allowed' => $allowed]
            );
        }

        return DB::transaction(function () use ($order, $to, $actorId) {
            $from = $order->status;
            $order->update(['status' => $to]);

            if ($to === 'cancelled') {
                foreach ($order->items()->with('variant')->get() as $item) {
                    $item->variant->increment('stock_quantity', $item->quantity);
                    StockMovement::query()->create([
                        'variant_id' => $item->variant_id,
                        'delta' => $item->quantity,
                        'reason' => 'return',
                        'order_id' => $order->id,
                        'actor_user_id' => $actorId,
                        'note' => 'Order cancelled, stock returned.',
                        'created_at' => now(),
                    ]);
                }
            }

            AuditLogger::log($actorId, 'order.status_changed', $order, ['status' => $from], ['status' => $to]);

            return $order->fresh();
        });
    }
}
