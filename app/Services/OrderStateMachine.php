<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;

/**
 * Allowed order transitions (spec §6.3). Server/admin only — no client
 * endpoint reaches this (AC-PAY-04). Cancelling after stock deduction
 * returns the quantity with a stock movement.
 *
 * Race safety (panel5 P0): the transition is decided on the row-locked
 * order inside the transaction, and the status write is conditional on
 * the status still being the one that was read. Two concurrent cancels
 * therefore cannot both pass: the second sees 'cancelled' under the lock
 * (or affects 0 rows) and is rejected, so stock is restored exactly once.
 * Variant rows are locked in ascending id order, matching checkout, so
 * cancel-vs-checkout cannot deadlock. A pre-existing 'return' movement
 * for the order also blocks a second restock (defence in depth).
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

    public function transition(Order $order, string $to, ?int $actorId = null, ?string $note = null): Order
    {
        return DB::transaction(function () use ($order, $to, $actorId, $note) {
            $locked = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $from = $locked->status;
            $allowed = self::TRANSITIONS[$from] ?? [];
            if (! in_array($to, $allowed, true)) {
                throw new SaveraApiException(
                    'INVALID_ORDER_TRANSITION',
                    'الانتقال ده لحالة الطلب مش مسموح.',
                    422,
                    ['from' => $from, 'to' => $to, 'allowed' => $allowed]
                );
            }

            $updated = Order::query()
                ->whereKey($locked->id)
                ->where('status', $from)
                ->update(['status' => $to]);
            if ($updated !== 1) {
                throw new SaveraApiException(
                    'INVALID_ORDER_TRANSITION',
                    'حالة الطلب اتغيّرت في نفس اللحظة. حدّث الصفحة وحاول تاني.',
                    409,
                    ['from' => $from, 'to' => $to]
                );
            }

            if ($to === 'cancelled') {
                $this->restockOnce($locked, $actorId);
            }

            // Customer-visible trail, same transaction as the status write:
            // a transition can never exist without its history row.
            OrderStatusHistory::record($locked, $from, $to, $actorId, $note);

            AuditLogger::log($actorId, 'order.status_changed', $locked, ['status' => $from], ['status' => $to]);

            return $locked->fresh();
        });
    }

    private function restockOnce(Order $order, ?int $actorId): void
    {
        $alreadyReturned = StockMovement::query()
            ->where('order_id', $order->id)
            ->where('reason', 'return')
            ->exists();
        if ($alreadyReturned) {
            return; // stock already restored; never restore twice
        }

        $items = $order->items()->orderBy('variant_id')->get();
        $variants = ProductVariant::query()->withTrashed()
            ->whereIn('id', $items->pluck('variant_id')->all())
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        foreach ($items as $item) {
            $variant = $variants[$item->variant_id] ?? null;
            if ($variant === null) {
                continue;
            }
            $variant->increment('stock_quantity', $item->quantity);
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
}
