<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Order;
use App\Services\Money;
use App\Services\ShippingService;

/**
 * Customer-facing order shape. Status starts at pending_confirmation and
 * payment unpaid — there is no fake "paid" state (AC-PAY-01). Unknown
 * shipping stays null with explicit not-final text (AC-PAY-05).
 */
final class OrderPresenter
{
    public static function present(Order $order): array
    {
        $order->loadMissing(['items', 'adjustments', 'statusHistory']);
        $shippingKnown = $order->shipping_amount !== null;

        return [
            'public_id' => $order->public_id,
            'order_number' => $order->order_number,
            'status' => $order->status,
            'payment_status' => $order->payment_status,
            // Null = not recorded yet (commerce slice); never guessed.
            'payment_method' => $order->payment_method,
            'delivery_method' => $order->delivery_method,
            'next_step_ar' => $order->status === 'pending_confirmation'
                ? 'طلبك وصل وبانتظار التأكيد من البراند. لسه ما فيش دفع تم.'
                : null,
            'currency' => $order->currency,
            'items' => $order->items->map(fn ($item) => [
                'product_name_ar' => $item->product_name_snapshot,
                'variant_label_ar' => $item->variant_label_snapshot,
                'sku' => $item->sku_snapshot,
                'unit_price' => Money::normalize((string) $item->unit_price),
                'quantity' => $item->quantity,
                'line_subtotal' => Money::normalize((string) $item->line_subtotal),
                'line_discount' => Money::normalize((string) $item->line_discount),
                'line_total' => Money::normalize((string) $item->line_total),
            ])->values(),
            'adjustments' => $order->adjustments->map(fn ($adj) => [
                'kind' => $adj->kind,
                'label_ar' => $adj->label_snapshot,
                'amount' => Money::normalize((string) $adj->amount),
            ])->values(),
            'subtotal' => Money::normalize((string) $order->subtotal),
            'discount_total' => Money::normalize((string) $order->discount_total),
            'tax_amount' => Money::normalize((string) $order->tax_amount),
            'tax_mode' => $order->tax_mode,
            'shipping_amount' => $shippingKnown ? Money::normalize((string) $order->shipping_amount) : null,
            'shipping_status' => $order->shipping_status,
            'shipping_text' => $shippingKnown ? null : ShippingService::UNKNOWN_TEXT,
            'grand_total' => $order->grand_total !== null ? Money::normalize((string) $order->grand_total) : null,
            'grand_total_is_final' => $shippingKnown && $order->grand_total !== null,
            'grand_total_text' => $shippingKnown ? null : ($order->delivery_method === 'pickup'
                ? ShippingService::PICKUP_GRAND_TOTAL_NOT_FINAL_TEXT
                : ShippingService::GRAND_TOTAL_NOT_FINAL_TEXT),
            'placed_at' => $order->placed_at?->toIso8601String(),
            // Empty for orders placed before PHASE 05 — never back-filled
            // with invented timestamps. Actor ids are not exposed.
            'status_history' => $order->statusHistory->map(fn ($h) => [
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'note' => $h->note,
                'created_at' => $h->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
