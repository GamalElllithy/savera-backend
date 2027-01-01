<?php

namespace App\Services\Payments;

use App\Services\SettingsRepository;

/**
 * Cash-on-delivery placeholder driver. No gateway, no keys, no external
 * call: an intent records that the customer will pay in cash, and only
 * an admin marks it paid after actual collection (PaymentService).
 * Disabled until operations record payment_cod_enabled = true — COD is
 * a business policy, not something code may assume on the client's
 * behalf.
 */
class CodPaymentDriver implements PaymentDriver
{
    public function __construct(private SettingsRepository $settings) {}

    public function key(): string
    {
        return 'cod';
    }

    public function labelAr(): string
    {
        return 'الدفع عند الاستلام';
    }

    public function labelEn(): string
    {
        return 'Cash on delivery';
    }

    public function isAvailable(): bool
    {
        return $this->settings->boolean('payment_cod_enabled');
    }

    public function unavailableReasonAr(): ?string
    {
        return $this->isAvailable() ? null : 'الدفع عند الاستلام لسه ما اتفعّلش.';
    }

    public function instructionsAr(): ?string
    {
        // Generic process copy, not client data: no amounts, no numbers.
        return $this->isAvailable()
            ? 'هتدفع كاش عند استلام الطلب، والمبلغ النهائي هيتأكد معاك قبل الشحن.'
            : null;
    }

    public function instructionsEn(): ?string
    {
        return $this->isAvailable()
            ? 'Pay in cash when your order arrives; the final amount is confirmed before shipping.'
            : null;
    }

    public function supportsCallback(): bool
    {
        return false;
    }
}
