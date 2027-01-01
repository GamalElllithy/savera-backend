<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A curated product grouping (PHASE 05). Localized name/description live in
 * name_ar/name_en columns for now, mirroring the legacy product columns;
 * reads go through localized() so a future collection_translations table
 * would not change the API shape. Empty until admin/client creates real
 * collections — nothing is seeded or invented.
 */
class Collection extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'slug', 'name_ar', 'name_en', 'description_ar', 'description_en',
        'image_url', 'status', 'sort_order',
    ];

    protected $casts = ['sort_order' => 'integer'];

    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'collection_product')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('collection_product.sort_order')
            ->orderBy('products.sort_order')
            ->orderBy('products.id');
    }

    public function activeProducts(): BelongsToMany
    {
        return $this->products()->where('products.status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /** Fallback: requested locale -> ar -> en -> null (empty = missing). */
    public function localized(string $field, string $locale): ?string
    {
        foreach (array_unique([$locale, 'ar', 'en']) as $candidate) {
            $value = $this->{"{$field}_{$candidate}"} ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }
}
