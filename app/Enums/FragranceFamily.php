<?php

namespace App\Enums;

/**
 * Fragrance family vocabulary — INTERNAL PENDING DATA ONLY.
 *
 * Retired from the finder for v1 (Brand seq 906, lily): this field is
 * not a finder filter, not a navigation option, and not a public
 * product fact/claim until its values are confirmed from a real
 * source. Nothing public may read it: SearchProductsRequest has no
 * fragrance_family/family rule, Product has no family scope, and
 * ProductResource does not expose the key. A stale client sending the
 * parameter is ignored. Worlds are curated manually and are never
 * derived from this field.
 *
 * What stays, deliberately: the products.fragrance_family column, this
 * enum (the recorded vocabulary + admin labels), the model cast, and
 * the admin-only recording path (Filament form /
 * ProductFinderFieldsRequest), so pending values can be recorded and
 * reviewed internally without being published as facts. Keeping the
 * vocabulary here is not a claim that any product belongs to a family.
 *
 * Extending the vocabulary later = add a case here, add its
 * Arabic/English label, and ship a migration that widens the
 * products_fragrance_family_check constraint (MySQL/PostgreSQL) to
 * match; internal validation and the admin form read this enum, so
 * they follow for free. Publishing/filtering on it again needs its
 * own decision once values are confirmed.
 */
enum FragranceFamily: string
{
    case SmokeResin = 'smoke_resin';
    case WhiteFloral = 'white_floral';
    case WoodyLeather = 'woody_leather';
    case CitrusMineral = 'citrus_mineral';
    case Musk = 'musk';
    case Gourmand = 'gourmand';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::SmokeResin => 'الدخان والراتنج',
            self::WhiteFloral => 'الزهر الأبيض',
            self::WoodyLeather => 'الخشب والجلد',
            self::CitrusMineral => 'الحمضيات والحجر',
            self::Musk => 'المسك',
            self::Gourmand => 'الحلو (غورماند)',
        };
    }

    public function labelEn(): string
    {
        return match ($this) {
            self::SmokeResin => 'Smoke & Resin',
            self::WhiteFloral => 'White Flowers',
            self::WoodyLeather => 'Wood & Leather',
            self::CitrusMineral => 'Citrus & Stone',
            self::Musk => 'Musk',
            self::Gourmand => 'Gourmand',
        };
    }

    /** Options for ADMIN select inputs only (never a public facet): value => Arabic label. */
    public static function optionsAr(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->labelAr();
        }

        return $options;
    }
}
