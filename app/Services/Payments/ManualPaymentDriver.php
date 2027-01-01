<?php

namespace App\Services\Payments;

use App\Services\SettingsRepository;

/**
 * Manual/offline payment placeholder driver (bank transfer, wallet, or
 * any channel operations run by hand). The transfer details themselves
 * are client data: they are read from settings
 * (payment_manual_instructions_ar/en) and stay null — with the method
 * unavailable — until operations record real instructions. Code never
 * invents an account number, wallet number, or provider name. An admin
 * marks the payment paid only after verifying receipt by hand.
 */
class ManualPaymentDriver implements PaymentDriver
{
    public function __construct(private SettingsRepository $settings) {}

    public function key(): string
    {
        return 'manual';
    }

    public function labelAr(): string
    {
        return 'تحويل يدوي';
    }

    public function labelEn(): string
    {
        return 'Manual transfer';
    }

    public function isAvailable(): bool
    {
        // Enabled flag AND recorded instructions: an enabled method with
        // nowhere to send money would strand the customer, so it stays
        // honestly unavailable until both exist.
        return $this->settings->boolean('payment_manual_enabled')
            && $this->instructionsAr() !== null;
    }

    public function unavailableReasonAr(): ?string
    {
        return $this->isAvailable() ? null : 'التحويل اليدوي لسه ما اتفعّلش.';
    }

    public function instructionsAr(): ?string
    {
        $value = $this->settings->get('payment_manual_instructions_ar');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function instructionsEn(): ?string
    {
        $value = $this->settings->get('payment_manual_instructions_en');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function supportsCallback(): bool
    {
        return false;
    }
}
