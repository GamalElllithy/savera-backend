<?php

namespace App\Services;

/**
 * Normalises a phone number to one E.164 form before hashing (spec §4.8):
 * 0155..., +20155... and 0020155... for the same Egyptian number must all
 * produce +20155... and therefore the same coupon per-customer hash.
 */
final class PhoneNormalizer
{
    public static function toE164(string $raw, ?string $defaultCountryCode = null): string
    {
        $defaultCountryCode ??= (string) config('savera.default_phone_country_code', '20');

        // Keep digits and a leading plus; drop spaces, dashes, parentheses.
        $clean = preg_replace('/[^\d+]/', '', trim($raw)) ?? '';
        $clean = preg_replace('/(?!^)\+/', '', $clean) ?? '';

        if (str_starts_with($clean, '00')) {
            $clean = '+'.substr($clean, 2);
        } elseif (str_starts_with($clean, '+')) {
            // already international
        } elseif (str_starts_with($clean, '0')) {
            $clean = '+'.$defaultCountryCode.substr($clean, 1);
        } elseif ($clean !== '') {
            $clean = '+'.$defaultCountryCode.$clean;
        }

        return $clean;
    }

    public static function hash(string $rawPhone): string
    {
        return hash('sha256', self::toE164($rawPhone));
    }
}
