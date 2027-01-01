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

        // Arabic-Indic (٠-٩) and Eastern Arabic (۰-۹) digits are digits:
        // fold them to ASCII first instead of stripping them, so a phone
        // typed on an Arabic keyboard normalises to the same E.164 form
        // (and the same coupon/order-lookup hash) as its ASCII twin.
        $raw = strtr($raw, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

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
