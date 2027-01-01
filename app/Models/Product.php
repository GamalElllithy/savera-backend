<?php

namespace App\Models;

use App\Enums\FragranceFamily;
use App\Enums\Intensity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'slug', 'name_ar', 'name_en', 'description_ar', 'description_en',
        'status', 'seo_title', 'seo_description', 'image_url', 'og_image_url', 'sort_order',
        // Finder fields (nullable; null = not recorded yet, never guessed).
        'fragrance_family', 'intensity', 'occasion_tags',
    ];

    protected $casts = [
        'fragrance_family' => FragranceFamily::class,
        'intensity' => Intensity::class,
        'occasion_tags' => 'array',
    ];

    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    public function activeVariants(): HasMany
    {
        return $this->variants()->where('status', 'active');
    }

    public function collections(): BelongsToMany
    {
        return $this->belongsToMany(Collection::class, 'collection_product')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('collection_product.sort_order');
    }

    /**
     * Editorial worlds this product is curated into (Brand seq 901).
     * Manual curation only — never derived from fragrance_family (a
     * pending field) and independent of collections(): worlds are
     * editorial discovery, collections are commercial grouping/offers.
     * Not exposed in the public product payload in this slice.
     */
    public function worlds(): BelongsToMany
    {
        return $this->belongsToMany(World::class, 'world_product')
            ->withPivot('sort_order')
            ->withTimestamps()
            // Pivot sort_order first, world id as the final
            // deterministic tiebreaker after sort_order.
            ->orderBy('world_product.sort_order')
            ->orderBy('worlds.id');
    }

    public function translations(): HasMany
    {
        return $this->hasMany(ProductTranslation::class);
    }

    public function translation(string $locale): ?ProductTranslation
    {
        if ($this->relationLoaded('translations')) {
            return $this->translations->firstWhere('locale', $locale);
        }

        return $this->translations()->where('locale', $locale)->first();
    }

    /**
     * Localized copy with the PHASE 05 fallback chain. For name/description:
     * translation[locale] -> legacy column {field}_{locale} ->
     * translation[other] -> legacy {field}_{other} -> null.
     * For notes/seo_* (no legacy column): translation[locale] ->
     * translation[other] -> null. Empty strings count as missing, so a
     * half-filled translation never blanks the storefront.
     */
    public function localized(string $field, string $locale): ?string
    {
        $other = $locale === 'ar' ? 'en' : 'ar';
        $candidates = [
            $this->translation($locale)?->{$field},
            $this->{"{$field}_{$locale}"} ?? null,
            $this->translation($other)?->{$field},
            $this->{"{$field}_{$other}"} ?? null,
        ];
        foreach ($candidates as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    // There are deliberately NO finder scopes: fragrance_family
    // (Brand seq 906), intensity and occasion_tags (same rule, Brand
    // seq 916) are retired from public filtering for v1 because their
    // values are client-pending and unconfirmed. The fields stay as
    // internal pending data only (fillable + casts above) until values
    // are confirmed from a real source. Re-adding a scope/filter for
    // any of them is a new product decision, not a wiring fix.

    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    /** Approved only — the public API never reads pending/rejected. */
    public function approvedReviews(): HasMany
    {
        return $this->reviews()->where('status', 'approved');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
