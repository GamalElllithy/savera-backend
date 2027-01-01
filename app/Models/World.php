<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

/**
 * A world (Brand seq 901): a managed editorial-discovery entity — a
 * curated story grouping with its own title, editorial description, and
 * documented hero image. Worlds are NOT collections: collections stay
 * the commercial grouping/offers surface with their own table and API,
 * and the two meanings are never merged. A product may sit in a world,
 * a collection, both, or neither; neither relation implies the other.
 *
 * fragrance_family stays a pending product field: nothing here reads it,
 * derives a world from it, or builds navigation/claims from it. Product
 * assignment is manual curation only (world_product.sort_order); no
 * assignment is seeded or invented.
 *
 * Publishability gate (binding): a world that is empty (no publicly
 * visible — i.e. active — products), whose hero image source/licence
 * is undocumented, that is missing either title (EN and AR are both
 * mandatory in v1 — no Arabic-only or English-only world, and the
 * public payload never falls back to one language's title in place of
 * the other), or whose hero alt text is missing in either language
 * must NOT be publishable and must NOT appear as a
 * working filter/public listing. Enforced in two layers:
 *   1. Write side: the saving hook below refuses the transition to
 *      'published' (and refuses stripping a gate field — title, hero
 *      documentation, hero alt text — from an already-published
 *      world) while the gate fails. publish() is the
 *      explicit entry point and throws the same refusal.
 *   2. Read side: scopePubliclyVisible() re-checks status, both
 *      titles, hero documentation and alt text, and non-emptiness on
 *      every public query, so a row
 *      forced to 'published' outside the model (legacy data, manual SQL,
 *      a future writer bug) still never surfaces until it qualifies —
 *      and a published world whose last active product is detached or
 *      disabled disappears from the public listing on its own.
 *
 * Localized title/description live in *_ar/*_en columns (Collection /
 * Journal pattern); reads go through localized() so a future
 * world_translations table would not change the API shape. Ships empty:
 * worlds are created by the admin with real editorial content.
 */
class World extends Model
{
    use SoftDeletes;

    public const STATUSES = ['draft', 'published'];

    /** Machine-readable publishability failure codes. */
    public const REASON_EMPTY = 'empty';
    public const REASON_HERO_UNDOCUMENTED = 'hero_image_undocumented';
    public const REASON_TITLES_INCOMPLETE = 'titles_incomplete';
    public const REASON_HERO_ALT_MISSING = 'hero_image_alt_missing';

    protected $fillable = [
        'slug', 'title_ar', 'title_en', 'description_ar', 'description_en',
        'hero_image_url', 'hero_image_source', 'hero_image_licence',
        'hero_image_alt_ar', 'hero_image_alt_en',
        'status', 'sort_order',
    ];

    // slug_active is a DB-generated column (slug while active, NULL
    // once soft-deleted; unique index in migration 000015). On
    // MySQL 8 (production + CI) that unique index is the slug
    // guarantee — a DB constraint, not an app-level check; if the
    // host ever moves to SQLite, the CASE variant in migration
    // 000015 is what must ship there (SQLite has no IF()). It is
    // deliberately not fillable and never exposed.
    protected $hidden = ['slug_active'];

    protected $casts = [
        'sort_order' => 'integer',
        // Only present when selected by scopeWithVisibleToPublicNow()
        // (admin table query); null/absent on ordinary reads.
        'visible_to_public_now' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (World $world): void {
            if ($world->status !== 'published') {
                return;
            }

            // Only police the moments that can break the invariant: the
            // transition into 'published', or an edit that strips a
            // gate field (either title, hero documentation, hero alt
            // text) from a published world. Unrelated edits to a
            // published world (e.g. fixing a description after its
            // products were disabled elsewhere) stay possible; the
            // read-side scope keeps such a world hidden meanwhile.
            $enteringPublished = ! $world->exists
                || $world->isDirty('status');
            $gateFieldsChanged = $world->isDirty([
                'title_ar', 'title_en',
                'hero_image_url', 'hero_image_source', 'hero_image_licence',
                'hero_image_alt_ar', 'hero_image_alt_en',
            ]);
            if (! $enteringPublished && ! $gateFieldsChanged) {
                return;
            }

            $reasons = $world->publishabilityReasons();
            if ($reasons !== []) {
                throw new DomainException(
                    'World is not publishable: '.implode(', ', $reasons).'.'
                );
            }
        });
    }

    public function products(): BelongsToMany
    {
        // Curated pivot order first; product sort_order breaks pivot
        // ties, and product id is the final deterministic tiebreaker
        // after sort_order (pre-landing fix, Brand seq 909/911).
        return $this->belongsToMany(Product::class, 'world_product')
            ->withPivot('sort_order')
            ->withTimestamps()
            ->orderBy('world_product.sort_order')
            ->orderBy('products.sort_order')
            ->orderBy('products.id');
    }

    /**
     * Slug uniqueness among active worlds is a DB constraint (unique
     * index on the generated slug_active column — on MySQL 8, the
     * production/CI database; the CASE variant in migration 000015
     * is what must ship if the host ever moves to SQLite), so it also
     * holds under races and on restore(). Convert that constraint failure
     * into an editor-readable validation error instead of surfacing
     * the raw database error. A soft-deleted world's slug is free to
     * reuse (its slug_active is NULL).
     */
    public function save(array $options = []): bool
    {
        try {
            return parent::save($options);
        } catch (QueryException $e) {
            if (self::isSlugUniqueViolation($e)) {
                throw ValidationException::withMessages([
                    'slug' => 'الرابط (slug) ده مستخدم بالفعل في عالم نشط تاني. اختار رابط مختلف.',
                ]);
            }
            throw $e;
        }
    }

    private static function isSlugUniqueViolation(QueryException $e): bool
    {
        $message = strtolower($e->getMessage());
        $unique = in_array((string) $e->getCode(), ['23000', '23505'], true)
            || str_contains($message, 'unique');

        return $unique && str_contains($message, 'slug');
    }

    public function activeProducts(): BelongsToMany
    {
        return $this->products()->where('products.status', 'active');
    }

    /**
     * Hero documentation is complete only when the image itself and both
     * documentation fields are present and non-blank. A URL alone is not
     * documentation; source/licence without an image documents nothing.
     */
    public function hasDocumentedHeroImage(): bool
    {
        return self::heroDocumented(
            $this->hero_image_url,
            $this->hero_image_source,
            $this->hero_image_licence,
        );
    }

    public static function heroDocumented(?string $url, ?string $source, ?string $licence): bool
    {
        foreach ([$url, $source, $licence] as $value) {
            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    /** Both titles present and non-blank (v1: no single-language world). */
    public function hasBothTitles(): bool
    {
        return self::titlesComplete($this->title_ar, $this->title_en);
    }

    public static function titlesComplete(?string $titleAr, ?string $titleEn): bool
    {
        return is_string($titleAr) && trim($titleAr) !== ''
            && is_string($titleEn) && trim($titleEn) !== '';
    }

    /** Hero alt text present and non-blank in both languages. */
    public function hasHeroAltText(): bool
    {
        return self::heroAltComplete($this->hero_image_alt_ar, $this->hero_image_alt_en);
    }

    public static function heroAltComplete(?string $altAr, ?string $altEn): bool
    {
        return is_string($altAr) && trim($altAr) !== ''
            && is_string($altEn) && trim($altEn) !== '';
    }

    /**
     * Why this world may not be published right now; empty = publishable.
     * "Empty" counts publicly visible (active) products only: a world
     * holding nothing but draft/disabled products would render as an
     * empty public page, which is exactly what the gate exists to stop.
     * An unsaved world has no products by construction, so creating a
     * world directly as 'published' is always refused — save the draft,
     * curate products, then publish.
     *
     * @return list<string> subset of REASON_* codes
     */
    public function publishabilityReasons(): array
    {
        $reasons = [];

        if (! $this->hasBothTitles()) {
            $reasons[] = self::REASON_TITLES_INCOMPLETE;
        }

        if (! $this->hasDocumentedHeroImage()) {
            $reasons[] = self::REASON_HERO_UNDOCUMENTED;
        }

        if (! $this->hasHeroAltText()) {
            $reasons[] = self::REASON_HERO_ALT_MISSING;
        }

        $activeCount = $this->exists
            ? $this->activeProducts()->count()
            : 0;
        if ($activeCount === 0) {
            $reasons[] = self::REASON_EMPTY;
        }

        return $reasons;
    }

    public function isPublishable(): bool
    {
        return $this->publishabilityReasons() === [];
    }

    /**
     * Explicit publish transition. Throws DomainException (via the saving
     * hook, with the same reason codes) when the gate fails; the status
     * is left untouched in that case.
     */
    public function publish(): bool
    {
        // Checked explicitly, not only via the saving hook: re-publishing
        // an already-'published' world that no longer qualifies (e.g.
        // its products were detached) must refuse too, even though the
        // status value itself would not change.
        $reasons = $this->publishabilityReasons();
        if ($reasons !== []) {
            throw new DomainException(
                'World is not publishable: '.implode(', ', $reasons).'.'
            );
        }

        $this->status = 'published';

        try {
            return $this->save();
        } catch (DomainException $e) {
            $this->status = $this->getOriginal('status') ?? 'draft';
            throw $e;
        }
    }

    public function unpublish(): bool
    {
        $this->status = 'draft';

        return $this->save();
    }

    public function isPublished(): bool
    {
        return $this->status === 'published';
    }

    /**
     * The only scope the public API may use: published AND both titles
     * present AND hero image documented AND hero alt text present in
     * both languages AND at least one active product. Anything else —
     * draft, empty, undocumented, missing a title or alt text,
     * missing — is indistinguishable from absent (the same public
     * 404; there is no pre-publish preview in v1).
     */
    public function scopePubliclyVisible(Builder $query): Builder
    {
        return $query
            ->where('worlds.status', 'published')
            // TRIM so whitespace-only values count as missing, matching
            // the has*() checks. TRIM() exists on
            // MySQL/SQLite/PostgreSQL alike.
            ->whereRaw("TRIM(COALESCE(worlds.title_ar, '')) != ''")
            ->whereRaw("TRIM(COALESCE(worlds.title_en, '')) != ''")
            ->whereRaw("TRIM(COALESCE(worlds.hero_image_url, '')) != ''")
            ->whereRaw("TRIM(COALESCE(worlds.hero_image_source, '')) != ''")
            ->whereRaw("TRIM(COALESCE(worlds.hero_image_licence, '')) != ''")
            ->whereRaw("TRIM(COALESCE(worlds.hero_image_alt_ar, '')) != ''")
            ->whereRaw("TRIM(COALESCE(worlds.hero_image_alt_en, '')) != ''")
            ->whereHas('activeProducts');
    }

    /**
     * "Visible to public now" computed IN the listing query (Brand
     * seq 921): selects a boolean `visible_to_public_now` per row as
     * `worlds.id IN (select worlds.id ... publiclyVisible())`, reusing
     * scopePubliclyVisible() verbatim as the subquery — the same
     * semantics by construction, never a parallel re-implementation
     * that could drift, and no query per row. The admin table
     * (WorldResource) must use this scope via modifyQueryUsing and
     * read the selected attribute; it must not call
     * isVisibleToPublicNow() per row.
     */
    public function scopeWithVisibleToPublicNow(Builder $query): Builder
    {
        if (empty($query->getQuery()->columns)) {
            $query->addSelect('worlds.*');
        }

        $visible = static::query()->publiclyVisible()->select('worlds.id');

        $query->selectRaw(
            'worlds.id IN ('.$visible->toSql().') as visible_to_public_now',
            $visible->getBindings()
        );

        return $query;
    }

    /**
     * "Visible to public now" for ONE record, computed from the same
     * publiclyVisible() scope the public API uses — never a parallel
     * re-implementation that could drift. For single-record checks
     * only; listings/admin table use scopeWithVisibleToPublicNow()
     * above so a published world that auto-hides (lost its last
     * active product, a title/alt/documentation field was cleared
     * outside the model, ...) is not silent to the editor, without a
     * query per row.
     */
    public function isVisibleToPublicNow(): bool
    {
        return $this->exists
            && static::query()->whereKey($this->getKey())->publiclyVisible()->exists();
    }

    /** Instance-level mirror of scopePubliclyVisible() for one record. */
    public function isPubliclyVisible(): bool
    {
        return $this->isVisibleToPublicNow();
    }

    /**
     * Localized read. Title and hero alt text are exact-locale only:
     * both languages are mandatory to publish, and the public site
     * must never surface one language in place of the other. Other
     * fields (description) keep the requested locale -> ar -> en
     * fallback. Empty/whitespace counts as missing.
     */
    public function localized(string $field, string $locale): ?string
    {
        $candidates = in_array($field, ['title', 'hero_image_alt'], true)
            ? [$locale]
            : array_unique([$locale, 'ar', 'en']);
        foreach ($candidates as $candidate) {
            $value = $this->{"{$field}_{$candidate}"} ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }
}
