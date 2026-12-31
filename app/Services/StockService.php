<?php

namespace App\Services;

use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\StockReservation;

/**
 * Stock reservation lifecycle (spec §5.4). Reservations exist only while a
 * production TTL is configured; without it, checkout still deducts stock
 * atomically under row locks, but no hold is placed at quote time.
 * NOTE: lockForUpdate() is a silent no-op on SQLite — a green race test on
 * SQLite proves "no oversell under serialised writes", not "locking works".
 * Locking stays unverified until MySQL/PostgreSQL (spec, Jody env note).
 */
class StockService
{
    public function __construct(private SettingsRepository $settings) {}

    public function reservationTtlMinutes(): ?int
    {
        $ttl = $this->settings->get('stock_reservation_ttl_minutes');

        return ($ttl === null || $ttl === '') ? null : (int) $ttl;
    }

    /**
     * Reserve cart quantities at checkout start; returns reservations made.
     * Re-quoting replaces the cart's previous hold instead of stacking, and
     * a line is only held when enough unreserved stock exists — a second
     * cart quoting the last unit gets no hold and is judged at confirm.
     */
    public function reserveForCart(int $cartId, array $lines): array
    {
        $ttl = $this->reservationTtlMinutes();
        if ($ttl === null) {
            return [];
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($cartId, $lines, $ttl) {
            StockReservation::query()
                ->where('cart_id', $cartId)->where('status', 'active')
                ->update(['status' => 'released']);

            $reservations = [];
            foreach ($lines as $line) {
                $variant = ProductVariant::query()->whereKey($line['variant']->id)
                    ->lockForUpdate()->firstOrFail();
                if ($line['quantity'] > $variant->availableQuantity(excludeCartId: $cartId)) {
                    continue;
                }
                $reservations[] = StockReservation::query()->create([
                    'variant_id' => $variant->id,
                    'cart_id' => $cartId,
                    'quantity' => $line['quantity'],
                    'status' => 'active',
                    'expires_at' => now()->addMinutes($ttl),
                ]);
            }

            return $reservations;
        });
    }

    /** Release expired reservations and document the return (AC-STOCK-04). */
    public function releaseExpiredReservations(): int
    {
        $expired = StockReservation::query()
            ->where('status', 'active')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($expired as $reservation) {
            $reservation->update(['status' => 'expired']);
            StockMovement::query()->create([
                'variant_id' => $reservation->variant_id,
                'delta' => 0, // hold released; stock_quantity itself never moved
                'reason' => 'reservation_released',
                'order_id' => $reservation->order_id,
                'note' => "Reservation {$reservation->id} expired, {$reservation->quantity} unit(s) available again.",
                'created_at' => now(),
            ]);
        }

        return $expired->count();
    }

    /** Manual admin adjustment: reason required, movement always written. */
    public function adjustManually(ProductVariant $variant, int $newQuantity, string $reason, ?int $actorId): void
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('A reason is required for manual stock adjustment.');
        }
        $delta = $newQuantity - $variant->stock_quantity;
        $variant->update(['stock_quantity' => $newQuantity]);
        StockMovement::query()->create([
            'variant_id' => $variant->id,
            'delta' => $delta,
            'reason' => 'manual_adjustment',
            'actor_user_id' => $actorId,
            'note' => $reason,
            'created_at' => now(),
        ]);
    }
}
