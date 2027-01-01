<?php

namespace Database\Seeders;

use App\Services\SettingsRepository;
use Illuminate\Database\Seeder;

/**
 * Seeds ONLY declared placeholders: every missing client input is recorded
 * as missing with a null value so admin shows "ناقص من العميل" instead of
 * hiding it (spec §4.12, §7). No prices, no rates, no phone numbers, no
 * shipping amounts are seeded anywhere in this codebase.
 */
class SaveraSettingsSeeder extends Seeder
{
    public function run(): void
    {
        $settings = app(SettingsRepository::class);

        // setIfMissing everywhere: re-running this seeder must never wipe
        // a value the client/operations already configured (panel5 P0).
        foreach (SettingsRepository::MISSING_CLIENT_INPUT_KEYS as $key) {
            $settings->setIfMissing($key, null);
        }

        // Spec-defined defaults, still pending client confirmation (§10.10).
        $settings->setIfMissing('coupon_min_basis', 'net_after_offers');
        $settings->setIfMissing('coupon_guest_limit_basis', 'phone');
        $settings->setIfMissing('coupon_stacking_enabled', false);
    }
}
