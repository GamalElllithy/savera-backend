<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Offer;
use App\Models\ProductVariant;

/**
 * Server-side quote: the only source of prices, discounts and totals
 * (spec §0.1). Recomputed from the database on every call; client-sent
 * money fields are rejected by the controllers before reaching here.
 */
class QuoteService
{
    public function __construct(
        private OfferEngine $offers,
        private CouponService $coupons,
        private SettingsRepository $settings,
        private ShippingService $shipping,
    ) {}

    /**
     * @param  array<int,array{variant:ProductVariant,quantity:int}>  $validatedLines
     * @param  ?string  $deliveryMethod  'delivery'|'pickup'|null. Null is
     *   the legacy unspecified case: amounts are computed as delivery
     *   (recorded governorate rate or honestly unknown) and no selection
     *   is implied. 'pickup' prices from the recorded pickup settings
     *   only and is refused while pickup is not available, so a quote
     *   can never present a pickup total operations have not enabled.
     * @return array quote payload (see README for the shape)
     */
    public function quote(array $validatedLines, ?string $couponCode = null, ?string $governorate = null, array $notices = [], ?string $deliveryMethod = null): array
    {
        $engineLines = [];
        $subtotal = '0.00';
        foreach ($validatedLines as $line) {
            $variant = $line['variant'];
            $engineLines[] = [
                'variant_id' => $variant->id,
                'quantity' => $line['quantity'],
                'unit_price' => (string) $variant->price,
            ];
            $subtotal = Money::add($subtotal, Money::mul((string) $variant->price, $line['quantity']));
        }

        $activeOffers = Offer::query()->where('status', 'active')->get()
            ->filter(fn (Offer $o) => $o->isCurrentlyActive())->values();
        $offerResult = $this->offers->evaluate($engineLines, $activeOffers);
        $netAfterOffers = Money::sub($subtotal, $offerResult['discount_total']);

        $couponPayload = null;
        $couponDiscount = '0.00';
        $couponModel = null;
        if ($couponCode !== null && $couponCode !== '') {
            $couponModel = $this->coupons->findByCode($couponCode);
            $couponDiscount = $this->coupons->evaluate($couponModel, $subtotal, $netAfterOffers);
            $couponPayload = [
                'code' => $couponModel->code,
                'discount' => $couponDiscount,
                'label_ar' => 'كوبون '.$couponModel->code,
            ];
        }

        $discountTotal = Money::add($offerResult['discount_total'], $couponDiscount);
        // Engine invariant, also a DB CHECK: discount never exceeds subtotal.
        $discountTotal = Money::clampDiscount($discountTotal, $subtotal);
        $net = Money::sub($subtotal, $discountTotal);

        // Per-line discounts: offers from the engine + coupon spread by net.
        $lineDiscounts = $offerResult['line_discounts'];
        if (Money::compare($couponDiscount, '0.00') > 0) {
            $lineDiscounts = $this->spreadCoupon($validatedLines, $lineDiscounts, $couponDiscount);
        }

        $tax = $this->taxFor($net);
        $shipping = $this->fulfilmentQuote($deliveryMethod, $governorate, $net);

        $grandTotal = null;
        $grandTotalIsFinal = false;
        if ($shipping['amount'] !== null && $tax['configured']) {
            $grandTotal = Money::add($net, $tax['added_amount'], $shipping['amount']);
            $grandTotalIsFinal = true;
        }

        $lines = [];
        foreach ($validatedLines as $line) {
            $variant = $line['variant'];
            $lineSubtotal = Money::mul((string) $variant->price, $line['quantity']);
            $lineDiscount = $lineDiscounts[$variant->id] ?? '0.00';
            $lines[] = [
                'variant_id' => $variant->id,
                'sku' => $variant->sku,
                'product_name_ar' => $variant->product->name_ar,
                'variant_label_ar' => $variant->label_ar,
                'unit_price' => Money::normalize((string) $variant->price),
                'quantity' => $line['quantity'],
                'available_quantity' => $variant->availableQuantity(),
                'line_subtotal' => $lineSubtotal,
                'line_discount' => $lineDiscount,
                'line_total' => Money::sub($lineSubtotal, $lineDiscount),
            ];
        }

        $adjustments = [];
        foreach ($offerResult['adjustments'] as $adj) {
            $adjustments[] = [
                'kind' => 'offer',
                'offer_id' => $adj['offer']->id,
                'code' => $adj['offer']->code,
                'label_ar' => $adj['offer']->name_ar,
                'amount' => $adj['amount'],
                'applications' => $adj['applications'],
                'units' => $adj['units'],
            ];
        }
        if ($couponPayload !== null && Money::compare($couponDiscount, '0.00') > 0) {
            $adjustments[] = [
                'kind' => 'coupon',
                'coupon_id' => $couponModel->id,
                'code' => $couponModel->code,
                'label_ar' => $couponPayload['label_ar'],
                'amount' => $couponDiscount,
                'applications' => 1,
                'units' => [],
            ];
        }

        $quote = [
            'currency' => config('savera.currency', 'EGP'),
            'lines' => $lines,
            'adjustments' => $adjustments,
            'subtotal' => $subtotal,
            'offer_discount_total' => $offerResult['discount_total'],
            'coupon' => $couponPayload,
            'discount_total' => $discountTotal,
            'net_after_discounts' => $net,
            'tax' => $tax,
            // Requested selection, null when unspecified (legacy): the
            // amounts above are delivery-computed in that case, but no
            // customer choice is claimed until checkout records one.
            'delivery_method' => $deliveryMethod,
            'shipping_amount' => $shipping['amount'],
            'shipping_status' => $shipping['status'],
            'shipping_text' => $shipping['text'],
            'grand_total' => $grandTotal,
            'grand_total_is_final' => $grandTotalIsFinal,
            'grand_total_text' => $grandTotalIsFinal ? null : ($deliveryMethod === 'pickup'
                ? ShippingService::PICKUP_GRAND_TOTAL_NOT_FINAL_TEXT
                : ShippingService::GRAND_TOTAL_NOT_FINAL_TEXT),
            'notices' => $notices,
            // Internal handles for checkout; stripped before API responses.
            '_coupon_model' => $couponModel,
            '_line_discounts' => $lineDiscounts,
        ];
        $quote['fingerprint'] = self::fingerprint($quote);

        return $quote;
    }

    /** Fingerprint of everything the customer saw; confirm must match it. */
    public static function fingerprint(array $quote): string
    {
        $material = [
            'lines' => array_map(fn ($l) => [$l['variant_id'], $l['quantity'], $l['unit_price']], $quote['lines']),
            'adjustments' => array_map(fn ($a) => [$a['kind'], $a['code'] ?? null, $a['amount']], $quote['adjustments']),
            'subtotal' => $quote['subtotal'],
            'discount_total' => $quote['discount_total'],
            'net_after_discounts' => $quote['net_after_discounts'],
            'tax' => [$quote['tax']['configured'], $quote['tax']['mode'], $quote['tax']['rate'], $quote['tax']['amount']],
            'shipping_amount' => $quote['shipping_amount'],
            // Checkout-wiring slice: the fingerprint binds the effective
            // fulfilment method + its status, so a pickup quote cannot
            // confirm as delivery (or vice versa) even when the amounts
            // happen to be equal. Unspecified quotes are delivery-
            // effective, matching a confirm that omits the selection or
            // explicitly picks delivery. Outstanding pre-slice
            // fingerprints stop matching and refresh via PRICE_CHANGED.
            'delivery_method' => $quote['delivery_method'] ?? 'delivery',
            'shipping_status' => $quote['shipping_status'],
        ];

        return hash('sha256', json_encode($material));
    }

    /** Public API shape: drop internal model handles. */
    public static function publicQuote(array $quote): array
    {
        unset($quote['_coupon_model'], $quote['_line_discounts']);

        return $quote;
    }

    /**
     * Fulfilment amount/status for the requested method, from recorded
     * data only. Delivery: recorded governorate rate or null
     * (pending_confirmation, the existing unknown-shipping flow).
     * Pickup: only while operations enabled it AND recorded a place
     * (ShippingService::pickupOption); its amount is the recorded
     * pickup_amount or null — never assumed free, explicit recorded
     * 0.00 stays free_confirmed. An unavailable pickup selection is
     * refused outright instead of silently quoting delivery instead.
     *
     * @return array{amount:?string,status:string,text:?string}
     */
    private function fulfilmentQuote(?string $deliveryMethod, ?string $governorate, string $net): array
    {
        if ($deliveryMethod === null || $deliveryMethod === 'delivery') {
            return $this->shipping->quote($governorate, $net);
        }
        if ($deliveryMethod !== 'pickup') {
            throw new SaveraApiException(
                'DELIVERY_METHOD_UNKNOWN',
                'طريقة الاستلام دي مش متاحة.',
                422,
                ['method' => $deliveryMethod]
            );
        }

        $pickup = $this->shipping->pickupOption();
        if (! $pickup['available']) {
            throw new SaveraApiException(
                'DELIVERY_METHOD_UNAVAILABLE',
                'الاستلام من المحل لسه ما اتفعّلش.',
                422,
                ['method' => 'pickup']
            );
        }

        return [
            'amount' => $pickup['amount'],
            'status' => $pickup['status'],
            'text' => $pickup['text'],
        ];
    }

    /**
     * Tax from client-recorded settings only. Unconfigured tax is reported,
     * never zero-filled as fact; checkout refuses to confirm (spec §4.9).
     */
    public function taxFor(string $net): array
    {
        $config = $this->settings->taxConfig();
        if ($config === null) {
            return [
                'configured' => false,
                'mode' => null,
                'rate' => null,
                'amount' => null,
                'added_amount' => null,
                'message_ar' => 'الضريبة محتاجة تأكيد العميل',
            ];
        }

        $rate = $config['rate'];
        if ($config['mode'] === 'exclusive') {
            $amount = Money::mul($net, $rate);

            return ['configured' => true, 'mode' => 'exclusive', 'rate' => $rate,
                'amount' => $amount, 'added_amount' => $amount, 'message_ar' => null];
        }

        // Inclusive: tax already inside the net; extract it for the record.
        $divisor = bcadd('1', $rate, 6);
        $netExTax = Money::roundRatio($net, '1', $divisor);
        $amount = Money::sub($net, $netExTax);

        return ['configured' => true, 'mode' => 'inclusive', 'rate' => $rate,
            'amount' => $amount, 'added_amount' => '0.00', 'message_ar' => null];
    }

    /** Split order tax across lines so line tax sums to order tax. */
    public function allocateTax(array $quote): array
    {
        $taxAmount = $quote['tax']['amount'] ?? '0.00';
        $weights = [];
        $total = '0.00';
        foreach ($quote['lines'] as $line) {
            $weights[$line['variant_id']] = $line['line_total'];
            $total = Money::add($total, $line['line_total']);
        }
        if ($weights === [] || Money::compare($total, '0.00') <= 0) {
            return array_map(fn () => '0.00', $weights);
        }
        $allocated = '0.00';
        $result = [];
        $ids = array_keys($weights);
        foreach ($ids as $i => $variantId) {
            $share = $i === count($ids) - 1
                ? Money::sub($taxAmount, $allocated)
                : Money::roundRatio($taxAmount, $weights[$variantId], $total);
            $allocated = Money::add($allocated, $share);
            $result[$variantId] = $share;
        }

        return $result;
    }

    private function spreadCoupon(array $validatedLines, array $lineDiscounts, string $couponDiscount): array
    {
        $weights = [];
        $total = '0.00';
        foreach ($validatedLines as $line) {
            $variant = $line['variant'];
            $net = Money::sub(
                Money::mul((string) $variant->price, $line['quantity']),
                $lineDiscounts[$variant->id] ?? '0.00'
            );
            if (Money::compare($net, '0.00') > 0) {
                $weights[$variant->id] = $net;
                $total = Money::add($total, $net);
            }
        }
        if ($weights === [] || Money::compare($total, '0.00') <= 0) {
            return $lineDiscounts;
        }
        $allocated = '0.00';
        $ids = array_keys($weights);
        foreach ($ids as $i => $variantId) {
            $share = $i === count($ids) - 1
                ? Money::sub($couponDiscount, $allocated)
                : Money::roundRatio($couponDiscount, $weights[$variantId], $total);
            $allocated = Money::add($allocated, $share);
            $lineDiscounts[$variantId] = Money::add($lineDiscounts[$variantId] ?? '0.00', $share);
        }

        return $lineDiscounts;
    }
}
