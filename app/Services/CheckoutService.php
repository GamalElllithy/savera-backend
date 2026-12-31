<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\StockMovement;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Order confirmation (spec §5.5, §6). One transaction:
 * lock variants in ascending id order -> re-read price/stock -> recompute
 * offers+coupon from scratch -> verify the quote fingerprint the customer
 * saw -> create order snapshots -> deduct stock + movements -> redeem
 * coupon under its row lock. Any failure rolls everything back; there is
 * no partial order and no charge before the stock question is settled.
 *
 * Preconditions that refuse before any order exists:
 *  - tax settings unrecorded (zero is not a neutral value, spec §4.9)
 *  - consent not recorded (spec §10 item 11)
 *  - empty cart (AC-API-03)
 * Idempotency: the same key returns the same order (AC-API-04).
 */
class CheckoutService
{
    public function __construct(
        private CartService $carts,
        private QuoteService $quotes,
        private SettingsRepository $settings,
    ) {}

    /**
     * @param  array{name:string,phone:string,email:?string,address_text:?string,governorate:?string}  $customer
     * @param  array{consent_text_version:?string,consented:bool}  $consent
     */
    public function confirm(
        Cart $cart,
        string $quoteFingerprint,
        array $customer,
        array $consent,
        string $idempotencyKey,
        ?User $user = null,
    ): Order {
        $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return $existing;
        }

        if (empty($consent['consented']) || empty($consent['consent_text_version'])) {
            throw new SaveraApiException(
                'CONSENT_REQUIRED',
                'لازم توافق على استخدام بياناتك لإتمام الطلب قبل التأكيد.',
                422
            );
        }

        if ($this->settings->taxConfig() === null) {
            throw new SaveraApiException(
                'TAX_NOT_CONFIGURED',
                'الضريبة محتاجة تأكيد العميل',
                422,
                ['missing_settings' => ['prices_include_tax', 'tax_rate']]
            );
        }

        try {
            return DB::transaction(function () use ($cart, $quoteFingerprint, $customer, $consent, $idempotencyKey, $user) {
                // Re-check inside the transaction for concurrent retries.
                $existing = Order::query()->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()->first();
                if ($existing !== null) {
                    return $existing;
                }

                $cart = Cart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
                ['lines' => $lines, 'notices' => $notices] = $this->carts->validatedLines($cart);

                if ($lines === []) {
                    throw new SaveraApiException('EMPTY_CART', 'السلة فاضية، مفيش طلب يتأكد.', 422);
                }

                // Lock variant rows in a fixed ascending order (deadlock-safe).
                $variantIds = collect($lines)->map(fn ($l) => $l['variant']->id)->sort()->values()->all();
                $locked = ProductVariant::query()->with('product')
                    ->whereIn('id', $variantIds)->orderBy('id')
                    ->lockForUpdate()->get()->keyBy('id');

                foreach ($lines as &$line) {
                    $variant = $locked[$line['variant']->id];
                    if (! $variant->isSellable()) {
                        throw new SaveraApiException('OUT_OF_STOCK', 'منتج في سلتك ما بقاش متاح.', 409, [
                            'variant_id' => $variant->id, 'available_quantity' => 0,
                        ]);
                    }
                    $available = $variant->availableQuantity(excludeCartId: $cart->id);
                    if ($line['quantity'] > $available) {
                        throw new SaveraApiException(
                            'OUT_OF_STOCK',
                            "المتاح حاليًا {$available} بس.",
                            409,
                            ['variant_id' => $variant->id, 'available_quantity' => $available]
                        );
                    }
                    $line['variant'] = $variant;
                }
                unset($line);

                // Lock the coupon row before any usage check/write (§4.8).
                $coupon = null;
                if ($cart->coupon_code !== null) {
                    $coupon = Coupon::query()
                        ->where('code', Coupon::normalizeCode($cart->coupon_code))
                        ->lockForUpdate()->first();
                }

                $quote = $this->quotes->quote(
                    $lines,
                    $coupon?->code,
                    $customer['governorate'] ?? null,
                    $notices
                );

                if (! hash_equals($quote['fingerprint'], $quoteFingerprint)) {
                    throw new SaveraApiException(
                        'PRICE_CHANGED',
                        'السعر أو العروض اتغيّرت من آخر ملخص شفته. راجع الملخص الجديد وأكّد عليه.',
                        409,
                        ['quote' => QuoteService::publicQuote($quote)]
                    );
                }

                if ($coupon !== null) {
                    $this->assertCouponRedeemable($coupon, $customer['phone'], $user);
                }

                $tax = $quote['tax'];
                $order = Order::query()->create([
                    'public_id' => (string) Str::uuid(),
                    'order_number' => $this->generateOrderNumber(),
                    'user_id' => $user?->id,
                    'customer_name' => $customer['name'],
                    'customer_phone' => $customer['phone'],
                    'customer_email' => $customer['email'] ?? null,
                    'address_text' => $customer['address_text'] ?? null,
                    'governorate' => $customer['governorate'] ?? null,
                    'status' => 'pending_confirmation',
                    'payment_status' => 'unpaid',
                    'subtotal' => $quote['subtotal'],
                    'discount_total' => $quote['discount_total'],
                    'tax_amount' => $tax['amount'],
                    'tax_mode' => $tax['mode'],
                    'tax_rate_snapshot' => $tax['rate'],
                    'shipping_amount' => $quote['shipping_amount'],
                    'shipping_status' => $quote['shipping_status'],
                    'grand_total' => $quote['grand_total'],
                    'currency' => $quote['currency'],
                    'idempotency_key' => $idempotencyKey,
                    'consent_text_version' => $consent['consent_text_version'],
                    'consented_at' => now(),
                    'placed_at' => now(),
                ]);

                $lineTax = $this->quotes->allocateTax($quote);
                foreach ($quote['lines'] as $line) {
                    $variant = $locked[$line['variant_id']];
                    $order->items()->create([
                        'variant_id' => $variant->id,
                        'product_name_snapshot' => $variant->product->name_ar,
                        'variant_label_snapshot' => $variant->label_ar,
                        'sku_snapshot' => $variant->sku,
                        'unit_price' => $line['unit_price'],
                        'quantity' => $line['quantity'],
                        'line_subtotal' => $line['line_subtotal'],
                        'line_discount' => $line['line_discount'],
                        'tax_amount' => $lineTax[$variant->id] ?? '0.00',
                        'line_total' => $line['line_total'],
                    ]);

                    $variant->decrement('stock_quantity', $line['quantity']);
                    StockMovement::query()->create([
                        'variant_id' => $variant->id,
                        'delta' => -$line['quantity'],
                        'reason' => 'order_confirmed',
                        'order_id' => $order->id,
                        'created_at' => now(),
                    ]);
                }

                foreach ($quote['adjustments'] as $adj) {
                    $order->adjustments()->create([
                        'kind' => $adj['kind'],
                        'offer_id' => $adj['offer_id'] ?? null,
                        'coupon_id' => $adj['coupon_id'] ?? null,
                        'label_snapshot' => $adj['label_ar'],
                        'amount' => $adj['amount'],
                        'details' => [
                            'code' => $adj['code'] ?? null,
                            'applications' => $adj['applications'] ?? 1,
                            'units' => $adj['units'] ?? [],
                        ],
                    ]);
                }

                if ($coupon !== null && Money::compare($quote['coupon']['discount'] ?? '0.00', '0.00') > 0) {
                    CouponRedemption::query()->create([
                        'coupon_id' => $coupon->id,
                        'order_id' => $order->id,
                        'user_id' => $user?->id,
                        'customer_phone_hash' => PhoneNormalizer::hash($customer['phone']),
                        'discount_amount' => $quote['coupon']['discount'],
                        'created_at' => now(),
                    ]);
                    $coupon->increment('usage_count');
                }

                // Convert any active reservations for this cart.
                $cart->update(['status' => 'converted', 'coupon_code' => null]);
                DB::table('stock_reservations')
                    ->where('cart_id', $cart->id)->where('status', 'active')
                    ->update(['status' => 'converted', 'order_id' => $order->id]);

                return $order->fresh(['items', 'adjustments']);
            });
        } catch (QueryException $e) {
            // Concurrent confirm with the same idempotency key won the race:
            // return its order instead of erroring (AC-API-04).
            $existing = Order::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null && $this->isUniqueViolation($e)) {
                return $existing;
            }
            throw $e;
        }
    }

    /**
     * Per-customer and total usage limits, checked under the coupon lock.
     * Guests are identified by E.164-normalised phone hash (spec §4.8);
     * the partial unique indexes are the last line of defence.
     */
    private function assertCouponRedeemable(Coupon $coupon, string $phone, ?User $user): void
    {
        if ($coupon->usage_limit !== null && $coupon->usage_count >= $coupon->usage_limit) {
            throw new SaveraApiException('COUPON_EXHAUSTED', 'الكوبون ده خلصت مرات استخدامه.', 422, [
                'coupon_code' => $coupon->code,
            ]);
        }

        if ($coupon->per_customer_limit === null) {
            return;
        }

        $guestBasis = $this->settings->get('coupon_guest_limit_basis');
        if ($user === null && $guestBasis === 'exempt') {
            return;
        }

        $query = CouponRedemption::query()->where('coupon_id', $coupon->id);
        if ($user !== null) {
            $query->where('user_id', $user->id);
        } else {
            $query->where('customer_phone_hash', PhoneNormalizer::hash($phone));
        }

        if ($query->count() >= $coupon->per_customer_limit) {
            throw new SaveraApiException(
                'COUPON_CUSTOMER_LIMIT_REACHED',
                'الكوبون ده اتستخدم قبل كده بنفس البيانات.',
                422,
                ['coupon_code' => $coupon->code]
            );
        }
    }

    private function generateOrderNumber(): string
    {
        // Human-facing, non-sequential enough to avoid leaking order volume.
        do {
            $number = 'SV-'.now()->format('ymd').'-'.strtoupper(Str::random(6));
        } while (Order::query()->where('order_number', $number)->exists());

        return $number;
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true)
            || str_contains(strtolower($e->getMessage()), 'unique');
    }
}
