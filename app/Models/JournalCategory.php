<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A journal grouping (commerce slice), mirroring Collection's shape:
 * localized *_ar/*_en columns, draft by default, public API returns
 * active only. Ships empty — categories are created by the admin with
 * real editorial names, never seeded with invented ones.
 */
class JournalCategory extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'slug', 'name_ar', 'name_en', 'description_ar', 'description_en',
        'status', 'sort_order',
    ];

    protected $casts = ['sort_order' => 'integer'];

    public function articles(): HasMany
    {
        return $this->hasMany(JournalArticle::class, 'category_id');
    }

    public function publishedArticles(): HasMany
    {
        return $this->articles()->published();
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
