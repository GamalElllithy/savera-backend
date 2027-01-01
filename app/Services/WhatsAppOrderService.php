<?php

namespace App\Services;

use App\Models\Order;

/**
 * WhatsApp order path (commerce slice): builds an order-summary message
 * and a wa.me deep link — but only from a client-confirmed number.
 *
 * The brand WhatsApp number is still an unconfirmed client input
 * (settings brand_whatsapp_number / config savera.brand_whatsapp_number,
 * both null by default). While it is null the path reports itself
 * disabled with an honest reason and NO link is generated; a fake or
 * placeholder number must never reach a customer. A recorded value that
 * does not normalise to a plausible international number is likewise
 * refused (invalid_configuration) instead of emitting a broken link.
 *
 * The message is built from order snapshots only (item names, prices,
 * totals as stored). Unknown shipping stays explicitly not-final —
 * the summary never presents a provisional total as the amount due.
 * Customer phone/email/full address are deliberately left out: the
 * customer sends this from their own WhatsApp, and the order number is
 * the reference the brand needs. Brand name is PENDING, so the greeting
 * stays neutral unless config savera.brand_name is recorded.
 */
class WhatsAppOrderService
{
    public function __construct(private SettingsRepository $settings) {}

    /**
     * @return array{available:bool,reason:?string,number:?string}
     *         number is digits-only international form, for wa.me only;
     *         controllers must not expose it beyond the generated link.
     */
    public function status(): array
    {
        $raw = $this->settings->get('brand_whatsapp_number')
            ?? config('savera.brand_whatsapp_number');

        if ($raw === null || trim((string) $raw) === '') {
            return ['available' => false, 'reason' => 'whatsapp_not_configured', 'number' => null];
        }

        $digits = ltrim(PhoneNormalizer::toE164((string) $raw), '+');
        if (! preg_match('/^\d{8,15}$/', $digits)) {
            return ['available' => false, 'reason' => 'whatsapp_invalid_configuration', 'number' => null];
        }

        return ['available' => true, 'reason' => null, 'number' => $digits];
    }

    public function isAvailable(): bool
    {
        return $this->status()['available'];
    }

    /** wa.me deep link, or null while the number is unconfirmed/invalid. */
    public function link(Order $order): ?string
    {
        $status = $this->status();
        if (! $status['available']) {
            return null;
        }

        return 'https://wa.me/'.$status['number'].'?text='.rawurlencode($this->message($order));
    }

    /** Order-summary message text (safe to show the customer as a preview). */
    public function message(Order $order): string
    {
        $order->loadMissing(['items', 'adjustments']);

        $brand = config('savera.brand_name');
        $lines = [];
        $lines[] = is_string($brand) && trim($brand) !== ''
            ? 'مرحبًا '.trim($brand).'،'
            : 'مرحبًا،';
        $lines[] = 'أنا بخصوص الطلب رقم '.$order->order_number.'.';
        $lines[] = '';
        $lines[] = 'المنتجات:';
        foreach ($order->items as $item) {
            $lines[] = '- '.$item->product_name_snapshot
                .' ('.$item->variant_label_snapshot.') × '.$item->quantity
                .' = '.Money::normalize((string) $item->line_total).' '.$order->currency;
        }
        foreach ($order->adjustments as $adjustment) {
            $lines[] = '- '.$adjustment->label_snapshot
                .': -'.Money::normalize((string) $adjustment->amount).' '.$order->currency;
        }
        $lines[] = '';
        $lines[] = 'المجموع الفرعي: '.Money::normalize((string) $order->subtotal).' '.$order->currency;
        if (Money::compare((string) $order->discount_total, '0') > 0) {
            $lines[] = 'الخصم: -'.Money::normalize((string) $order->discount_total).' '.$order->currency;
        }
        // Label follows the recorded selection: a pickup order is not
        // described as shipping. Null (pre-wiring orders) keeps the
        // legacy shipping wording; nothing is guessed.
        $fulfilmentLabel = $order->delivery_method === 'pickup' ? 'الاستلام' : 'الشحن';
        if ($order->shipping_amount !== null) {
            $lines[] = $fulfilmentLabel.': '.Money::normalize((string) $order->shipping_amount).' '.$order->currency;
        } else {
            $lines[] = $fulfilmentLabel.': '.ShippingService::UNKNOWN_TEXT;
        }
        if ($order->grand_total !== null && $order->shipping_amount !== null) {
            $lines[] = 'الإجمالي النهائي: '.Money::normalize((string) $order->grand_total).' '.$order->currency;
        } else {
            $lines[] = $order->delivery_method === 'pickup'
                ? ShippingService::PICKUP_GRAND_TOTAL_NOT_FINAL_TEXT
                : ShippingService::GRAND_TOTAL_NOT_FINAL_TEXT;
        }
        $lines[] = '';
        $lines[] = 'الاسم: '.$order->customer_name;
        if ($order->governorate !== null && trim((string) $order->governorate) !== '') {
            $lines[] = 'المحافظة: '.$order->governorate;
        }

        return implode("\n", $lines);
    }
}
