<?php

namespace App\Enums;

/**
 * Perceived intensity vocabulary — INTERNAL PENDING DATA ONLY.
 *
 * Retired from the finder for v1 (Brand seq 916, lily, same rule as
 * fragrance_family seq 906): values are client-pending and
 * unconfirmed, so intensity is not a finder filter, not a
 * navigation/facet option, and not a public product fact/claim until
 * confirmed from a real source. Nothing public may read it:
 * SearchProductsRequest has no intensity rule (a stale parameter is
 * ignored and named in meta.ignored_params), Product has no intensity
 * scope, and ProductResource does not expose the key.
 *
 * What stays, deliberately: the products.intensity column, this enum
 * (light / medium / strong + admin labels), the model cast, and the
 * admin-only recording path (Filament form /
 * ProductFinderFieldsRequest), so pending values can be recorded and
 * reviewed internally without being published as facts. Null on the
 * product means not recorded yet, never a guessed middle. Keeping
 * the vocabulary is not a claim about any product's intensity.
 */
enum Intensity: string
{
    case Light = 'light';
    case Medium = 'medium';
    case Strong = 'strong';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    public function labelAr(): string
    {
        return match ($this) {
            self::Light => 'خفيف',
            self::Medium => 'متوسط',
            self::Strong => 'قوي',
        };
    }

    public function labelEn(): string
    {
        return match ($this) {
            self::Light => 'Light',
            self::Medium => 'Medium',
            self::Strong => 'Strong',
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
