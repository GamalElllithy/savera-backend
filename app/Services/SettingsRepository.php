<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Reads runtime settings. A missing client input returns null and stays
 * flagged is_missing_client_input — it never silently becomes a default
 * (spec §4.12). Only the two spec-defined coupon bases and the stacking
 * switch fall back to config defaults.
 */
class SettingsRepository
{
    /** Keys that must come from the client/operations; no code default exists. */
    public const MISSING_CLIENT_INPUT_KEYS = [
        'brand_whatsapp_number',
        'checkout_button_color',
        'stock_reservation_ttl_minutes',
        'guest_cart_ttl_days',
        'prices_include_tax',
        'tax_rate',
        'customer_data_retention_days',
        'privacy_consent_text_version',
        'offers_valid_until_note',
        // Commerce slice: payment/shipping/pickup operations inputs.
        // Null until the client/operations decide — code never assumes
        // COD, manual-transfer details, or a pickup point/address/fee.
        'payment_cod_enabled',
        'payment_manual_enabled',
        'payment_manual_instructions_ar',
        'payment_manual_instructions_en',
        'pickup_enabled',
        'pickup_label_ar',
        'pickup_label_en',
        'pickup_address_ar',
        'pickup_address_en',
        'pickup_instructions_ar',
        'pickup_instructions_en',
        'pickup_amount',
    ];

    public function get(string $key): mixed
    {
        $setting = Setting::query()->find($key);
        if ($setting !== null) {
            $value = $setting->value;

            return is_array($value) && array_key_exists('value', $value) ? $value['value'] : $value;
        }

        return match ($key) {
            'coupon_min_basis' => config('savera.coupon_min_basis', 'net_after_offers'),
            'coupon_guest_limit_basis' => config('savera.coupon_guest_limit_basis', 'phone'),
            'coupon_stacking_enabled' => config('savera.coupon_stacking_enabled', false),
            default => null,
        };
    }

    /**
     * Boolean setting with honest default: unrecorded (null) is false.
     * Accepts real booleans and the string forms an admin form may save.
     */
    public function boolean(string $key): bool
    {
        $value = $this->get($key);

        return $value === true || $value === 1 || $value === '1'
            || (is_string($value) && strtolower(trim($value)) === 'true');
    }

    public function has(string $key): bool
    {
        $value = $this->get($key);

        return $value !== null && $value !== '';
    }

    public function set(string $key, mixed $value, ?int $actorId = null): Setting
    {
        return Setting::query()->updateOrCreate(
            ['key' => $key],
            [
                'value' => ['value' => $value],
                'is_missing_client_input' => in_array($key, self::MISSING_CLIENT_INPUT_KEYS, true)
                    && ($value === null || $value === ''),
                'updated_by' => $actorId,
            ]
        );
    }

    /**
     * Write only when the key has no recorded value yet. Seeders use this
     * so re-running them can never wipe a value the client/operations
     * already configured back to a placeholder.
     */
    public function setIfMissing(string $key, mixed $value, ?int $actorId = null): Setting
    {
        $existing = Setting::query()->find($key);
        if ($existing !== null) {
            $current = is_array($existing->value) && array_key_exists('value', $existing->value)
                ? $existing->value['value']
                : $existing->value;
            if ($current !== null && $current !== '') {
                return $existing;
            }
        }

        return $this->set($key, $value, $actorId);
    }

    /** Tax is configured only when BOTH inputs are recorded (spec §4.9). */
    public function taxConfig(): ?array
    {
        $inclusive = $this->get('prices_include_tax');
        $rate = $this->get('tax_rate');

        if ($inclusive === null || $rate === null || $rate === '') {
            return null;
        }

        return [
            'mode' => $inclusive ? 'inclusive' : 'exclusive',
            'rate' => (string) $rate, // decimal fraction as supplied by the client
        ];
    }
}
