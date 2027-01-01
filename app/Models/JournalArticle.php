<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A journal article (commerce slice). Draft by default; the public API
 * returns published articles only, and a future published_at is a
 * schedule — the article stays hidden until its time, so nothing is
 * ever labelled live/published before it is. Localized title/excerpt/
 * body live in *_ar/*_en columns (Collection pattern); reads go through
 * localized() so a future translations table would not change the API.
 * Ships empty: no seeded or invented editorial content.
 */
class JournalArticle extends Model
{
    use SoftDeletes;

    public const STATUSES = ['draft', 'published', 'archived'];

    protected $fillable = [
        'category_id', 'slug', 'title_ar', 'title_en', 'excerpt_ar',
        'excerpt_en', 'body_ar', 'body_en', 'cover_image_url', 'status',
        'published_at', 'author_user_id', 'seo_title', 'seo_description',
        'featured',
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'featured' => 'boolean',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(JournalCategory::class, 'category_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_user_id');
    }

    /** Publicly visible: published and not scheduled for the future. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', 'published')
            ->where(fn (Builder $q) => $q->whereNull('published_at')
                ->orWhere('published_at', '<=', now()));
    }

    public function isPubliclyVisible(): bool
    {
        return $this->status === 'published'
            && ($this->published_at === null || $this->published_at->lessThanOrEqualTo(now()));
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
