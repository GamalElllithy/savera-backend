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
