<?php

namespace App\Enums;

/**
 * Occasion tags vocabulary — INTERNAL PENDING DATA ONLY.
 *
 * Retired from the finder for v1 (Brand seq 916, lily, same rule as
 * fragrance_family seq 906): values are client-pending and
 * unconfirmed, so occasion_tags is not a finder filter, not a
 * navigation/facet option, and not a public product fact/claim until
 * confirmed from a real source. Nothing public may read it:
 * SearchProductsRequest has no occasion/occasion_tags rule (a stale
 * parameter is ignored and named in meta.ignored_params), Product has
 * no occasion-tags scope, and ProductResource does not expose the key.
 *
 * What stays, deliberately: the products.occasion_tags JSON column
 * (see the finder fields migration for the storage rationale), this
 * enum (daytime / evening / occasion / daily + admin labels), the
 * model cast, and the admin-only recording path (Filament form /
 * ProductFinderFieldsRequest), so pending values can be recorded and
 * reviewed internally without being published as facts. This enum is
 * the single vocabulary every internal writer validates against.
 * Keeping the vocabulary is not a claim about any product.
 */
enum Occasion: string
{
    case Daytime = 'daytime';
    case Evening = 'evening';
    case SpecialOccasion = 'occasion';
    case Daily = 'daily';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::Daytime => 'نهاري',
            self::Evening => 'مسائي',
            self::SpecialOccasion => 'مناسبة',
            self::Daily => 'يومي',
        };
    }

    public function labelEn(): string
    {
        return match ($this) {
            self::Daytime => 'Daytime',
            self::Evening => 'Evening',
            self::SpecialOccasion => 'Occasion',
            self::Daily => 'Daily',
        };
    }

    /** Options for ADMIN multi-select inputs only (never a public facet): value => Arabic label. */
    public static function optionsAr(): array
    {
        $options = [];
        foreach (self::cases() as $case) {
            $options[$case->value] = $case->labelAr();
        }

        return $options;
    }
}
