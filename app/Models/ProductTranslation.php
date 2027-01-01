<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One locale's product copy (PHASE 05). Additive to the legacy
 * name_ar/name_en columns, which remain readable/writable for backward
 * compatibility; see Product::localized() for the fallback chain and the
 * migration docblock for the backfill + future column-retirement path.
 */
class ProductTranslation extends Model
{
    public const LOCALES = ['ar', 'en'];

    protected $fillable = [
        'product_id', 'locale', 'name', 'description', 'notes',
        'seo_title', 'seo_description',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
