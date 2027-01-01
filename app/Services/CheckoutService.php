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
use App\Services\Payments\PaymentService;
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
 * Idempotency: the same key returns the same order (AC-API-04) — but the
 * key is scoped to its owner (account, or the guest cart it was first used
 * with) and bound to a hash of the confirm payload. The same key under a
 * different owner is a different key (no cross-customer order disclosure);
 * the same owner reusing the key with a different payload is a 409, never
 * a silent return of an order they did not just ask for.
 *
 * Method selection (checkout-wiring slice): confirm accepts an optional
 * payment_method + delivery_method selection, validated server-side
 * against recorded availability only and persisted on the order
 * (orders.payment_method/delivery_method, nullable since migration
 * 000012). Optional, not required, on purpose: omitting both keeps the
 * legacy flow (null = not recorded) so checkout is never blocked while
 * no payment driver is enabled yet, and existing clients keep working;
 * the storefront can require a choice in its UI once options exist.
 * An explicit selection is strict:
 *  - payment_method must be a registered, currently available driver
 *    (PaymentService::assertMethodAvailable — COD/manual placeholders
 *    stay disabled until operations enable them, manual also needs
 *    recorded instructions; unknown strings cannot invent a provider);
 *  - delivery_method 'delivery' is the existing path (recorded
 *    governorate rate, or honestly unknown + not-final total);
 *    'pickup' only while operations enabled it and recorded a place,
 *    priced by the recorded pickup_amount or null (never assumed
 *    free; explicit recorded 0.00 is free_confirmed) via QuoteService,
 *    so the quote fingerprint the customer saw covers the amount.
 * Selection is recorded, not charged: no payment intent is created at
 * confirm and payment_status stays 'unpaid'. Intent creation remains
 * the payments endpoint and is still refused while the total is not
 * final. Client money fields are rejected by the controller as before.
 */
class CheckoutService
{
    public function __construct(
        private CartService $carts,
        private QuoteService $quotes,
        private SettingsRepository $settings,
        private PaymentService $payments,
        private ShippingService $shipping,
    ) {}

    /**
     * @param  array{name:string,phone:string,email:?string,address_text:?string,governorate:?string}  $customer
     * @param  array{consent_text_version:?string,consented:bool}  $consent
     * @param  array{payment_method:?string,delivery_method:?string}  $selection
     *   Optional method selection; missing/null/'' means not recorded.
     */
    public function confirm(
        Cart $cart,
        string $quoteFingerprint,
        array $customer,
        array $consent,
        string $idempotencyKey,
        ?User $user = null,
        array $selection = [],
    ): Order {
        $selection = self::normalizeSelection($selection);
        $scope = self::idempotencyScope($cart, $user);
        $payloadHash = self::payloadHash($cart, $quoteFingerprint, $customer, $consent, $selection);
        $legacyPayloadHash = self::legacyPayloadHash($cart, $quoteFingerprint, $customer, $consent);

        // Idempotent replay is checked before consent/tax/cart-status so a
        // retry after a timeout returns the original order even though its
        // cart is now converted. Scope+payload binding (above) is what
        // makes returning it safe. Selection availability is likewise not
        // re-checked on replay: the order already recorded the choice the
        // customer made, even if operations disabled the method since.
        $existing = $this->findByIdempotency($scope, $idempotencyKey);
        if ($existing !== null) {
            return $this->assertSamePayload($existing, $payloadHash, $legacyPayloadHash, $selection);
        }

        if (empty($consent['consented']) || empty($consent['consent_text_version'])) {
            throw new SaveraApiException(
                'CONSENT_REQUIRED',
                'لازم توافق على استخدام بياناتك لإتمام الطلب قبل التأكيد.',
                422
            );
        }

        // The version the customer consented to must be the version the
        // brand currently publishes. An unrecorded version is a missing
        // client input: refuse rather than record consent to a text nobody
        // approved (same rule as unconfigured tax below).
        $currentConsentVersion = $this->settings->get('privacy_consent_text_version');
        if ($currentConsentVersion === null || $currentConsentVersion === '') {
            throw new SaveraApiException(
                'CONSENT_NOT_CONFIGURED',
                'نص الموافقة على استخدام البيانات لسه ما اتحددش من الإدارة.',
                422,
                ['missing_settings' => ['privacy_consent_text_version']]
            );
        }
        if (! hash_equals((string) $currentConsentVersion, (string) $consent['consent_text_version'])) {
            throw new SaveraApiException(
                'CONSENT_VERSION_MISMATCH',
                'نص الموافقة اتحدّث. راجعه ووافق عليه من جديد قبل التأكيد.',
                409,
                ['current_consent_text_version' => (string) $currentConsentVersion]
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

        $this->assertSelectionAvailable($selection);

        try {
            return DB::transaction(function () use ($cart, $quoteFingerprint, $customer, $consent, $idempotencyKey, $user, $scope, $payloadHash, $legacyPayloadHash, $selection) {
                // Re-check inside the transaction for concurrent retries.
                $existing = Order::query()
                    ->where('idempotency_scope', $scope)
                    ->where('idempotency_key', $idempotencyKey)
                    ->lockForUpdate()->first();
                if ($existing !== null) {
                    return $this->assertSamePayload($existing, $payloadHash, $legacyPayloadHash, $selection);
                }

                $cart = Cart::query()->whereKey($cart->id)->lockForUpdate()->firstOrFail();
                if ($cart->status !== 'active') {
                    // Converted carts reach here only when the key is new:
                    // a second order from the same cart is refused, never
                    // silently duplicated.
                    throw new SaveraApiException(
                        'CART_NOT_ACTIVE',
                        'السلة دي اتحوّلت لطلب قبل كده. ابدأ سلة جديدة لطلب جديد.',
                        409,
                        ['status' => $cart->status]
                    );
                }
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

                // Recomputed with the selected fulfilment method, so
                // the fingerprint check below covers the pickup amount
                // (or its honest null) exactly as quoted. If pickup was
                // disabled after the pre-check, QuoteService refuses
                // here instead of silently falling back to delivery.
                $quote = $this->quotes->quote(
                    $lines,
                    $coupon?->code,
                    $customer['governorate'] ?? null,
                    $notices,
                    $selection['delivery_method']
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
                    // Selection recorded, nothing charged: no intent is
                    // created at confirm, so the order stays unpaid
                    // until the payments endpoint + an admin (or a
                    // future signed callback) move it.
                    'payment_status' => 'unpaid',
                    'payment_method' => $selection['payment_method'],
                    'delivery_method' => $selection['delivery_method'],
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
                    'idempotency_scope' => $scope,
                    'idempotency_payload_hash' => $payloadHash,
                    'cart_id' => $cart->id,
                    'consent_text_version' => $consent['consent_text_version'],
                    'consented_at' => now(),
                    'placed_at' => now(),
                ]);

                // Placement entry of the customer-visible status trail
                // (PHASE 05), inside the checkout transaction.
                \App\Models\OrderStatusHistory::record(
                    $order, null, 'pending_confirmation', $user?->id
                );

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

                $fresh = $order->fresh(['items', 'adjustments']);
                // fresh() re-reads the row, so the new instance loses
                // wasRecentlyCreated; restore it or CheckoutController
                // flags this first confirm as an idempotent replay
                // (X-Idempotency-Replayed) — only true replays, which
                // return the pre-existing order above, carry that header.
                $fresh->wasRecentlyCreated = true;

                return $fresh;
            });
        } catch (QueryException $e) {
            // Concurrent confirm with the same scoped idempotency key won
            // the race: return its order instead of erroring (AC-API-04).
            // A unique violation with no scoped order (e.g. a coupon race)
            // is rethrown, never masked as someone else's order.
            $existing = $this->findByIdempotency($scope, $idempotencyKey);
            if ($existing !== null && $this->isUniqueViolation($e)) {
                return $this->assertSamePayload($existing, $payloadHash, $legacyPayloadHash, $selection);
            }
            throw $e;
        }
    }

    /**
     * Owner scope for an idempotency key. Accounts scope to the user;
     * guests scope to the cart the key was first used with (the guest
     * token already proved ownership of that cart in CartService::resolve).
     * Hashed so the stored value leaks neither user id nor cart id.
     */
    public static function idempotencyScope(Cart $cart, ?User $user): string
    {
        return hash('sha256', $user !== null ? 'user:'.$user->id : 'guest-cart:'.$cart->public_id);
    }

    /** Canonical hash of everything the confirm asks for, selection included. */
    public static function payloadHash(Cart $cart, string $quoteFingerprint, array $customer, array $consent, array $selection = []): string
    {
        $selection = self::normalizeSelection($selection);

        return hash('sha256', json_encode([
            'cart_id' => $cart->public_id,
            'quote_fingerprint' => $quoteFingerprint,
            'name' => trim((string) ($customer['name'] ?? '')),
            'phone' => PhoneNormalizer::toE164((string) ($customer['phone'] ?? '')),
            'email' => isset($customer['email']) ? mb_strtolower(trim((string) $customer['email'])) : null,
            'address_text' => $customer['address_text'] ?? null,
            'governorate' => $customer['governorate'] ?? null,
            'consent_text_version' => $consent['consent_text_version'] ?? null,
            'payment_method' => $selection['payment_method'],
            'delivery_method' => $selection['delivery_method'],
        ], JSON_UNESCAPED_UNICODE));
    }

    /**
     * Pre-wiring payload hash (no selection fields). Only used so an
     * order confirmed before this slice still replays on an identical
     * no-selection retry after deploy, instead of 409ing on the hash
     * format change alone. A retry that adds a selection never matches
     * the legacy hash path (see assertSamePayload).
     */
    private static function legacyPayloadHash(Cart $cart, string $quoteFingerprint, array $customer, array $consent): string
    {
        return hash('sha256', json_encode([
            'cart_id' => $cart->public_id,
            'quote_fingerprint' => $quoteFingerprint,
            'name' => trim((string) ($customer['name'] ?? '')),
            'phone' => PhoneNormalizer::toE164((string) ($customer['phone'] ?? '')),
            'email' => isset($customer['email']) ? mb_strtolower(trim((string) $customer['email'])) : null,
            'address_text' => $customer['address_text'] ?? null,
            'governorate' => $customer['governorate'] ?? null,
            'consent_text_version' => $consent['consent_text_version'] ?? null,
        ], JSON_UNESCAPED_UNICODE));
    }

    /** @return array{payment_method:?string,delivery_method:?string} */
    public static function normalizeSelection(array $selection): array
    {
        $normalize = function (mixed $value): ?string {
            if (! is_string($value)) {
                return null;
            }
            $value = trim($value);

            return $value === '' ? null : $value;
        };

        return [
            'payment_method' => $normalize($selection['payment_method'] ?? null),
            'delivery_method' => $normalize($selection['delivery_method'] ?? null),
        ];
    }

    /**
     * Explicit selections must match recorded availability; omitted
     * selections record nothing and refuse nothing. Error codes mirror
     * PaymentService (payment) and QuoteService (delivery) so clients
     * see one vocabulary whichever layer refuses first.
     */
    private function assertSelectionAvailable(array $selection): void
    {
        if ($selection['payment_method'] !== null) {
            $this->payments->assertMethodAvailable($selection['payment_method']);
        }

        $deliveryMethod = $selection['delivery_method'];
        if ($deliveryMethod === null || $deliveryMethod === 'delivery') {
            // Delivery is the existing fulfilment path: a recorded rate
            // prices it, an unrecorded one stays honestly unknown with
            // a not-final total (never a refused order, never 0).
            return;
        }
        if ($deliveryMethod !== 'pickup') {
            throw new SaveraApiException(
                'DELIVERY_METHOD_UNKNOWN',
                'طريقة الاستلام دي مش متاحة.',
                422,
                ['method' => $deliveryMethod]
            );
        }
        if (! $this->shipping->pickupAvailable()) {
            throw new SaveraApiException(
                'DELIVERY_METHOD_UNAVAILABLE',
                'الاستلام من المحل لسه ما اتفعّلش.',
                422,
                ['method' => 'pickup']
            );
        }
    }

    private function findByIdempotency(string $scope, string $key): ?Order
    {
        return Order::query()
            ->where('idempotency_scope', $scope)
            ->where('idempotency_key', $key)
            ->first();
    }

    private function assertSamePayload(
        Order $existing,
        string $payloadHash,
        ?string $legacyPayloadHash = null,
        array $selection = [],
    ): Order {
        // Orders placed before payload binding have a null hash; the scoped
        // key alone still identifies them as this owner's retry.
        if ($existing->idempotency_payload_hash === null) {
            return $existing;
        }
        if (hash_equals($existing->idempotency_payload_hash, $payloadHash)) {
            return $existing;
        }
        // Order confirmed before method selection existed, retried after
        // deploy with no selection added: same request, original order.
        $selection = self::normalizeSelection($selection);
        if ($legacyPayloadHash !== null
            && $selection['payment_method'] === null
            && $selection['delivery_method'] === null
            && hash_equals($existing->idempotency_payload_hash, $legacyPayloadHash)) {
            return $existing;
        }

        throw new SaveraApiException(
            'IDEMPOTENCY_KEY_REUSED',
            'مفتاح التأكيد ده اتستخدم قبل كده لطلب مختلف. حدّث الصفحة وحاول تاني.',
            409
        );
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
