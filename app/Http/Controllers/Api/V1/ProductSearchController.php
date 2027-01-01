<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SearchProductsRequest;
use App\Http\Resources\Api\V1\ProductResource;
use App\Models\Product;
use App\Services\LocaleResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * Catalogue search (PHASE 05): name/description in ar+en (legacy columns
 * AND translation rows), fragrance notes when supplied, variant SKU/label.
 * Filters: collection slug, availability, price range over active
 * variants. Paginated; empty results are data: [] with total 0 — there
 * are deliberately no "did you mean" suggestions, fake or otherwise.
 *
 * All three finder fields are retired from public filtering for v1
 * (fragrance_family Brand seq 906; intensity and occasion_tags by the
 * same rule, Brand seq 916): their values are client-pending and
 * unconfirmed. A stale `fragrance_family`/`family`/`intensity`/
 * `occasion`/`occasion_tags` query parameter is ignored (no rule, no
 * scope call), never a 422, and must not filter, hide, or show any
 * product; none of the fields is exposed in the public payload.
 * Ignoring is visible: `meta.ignored_params` names the retired
 * parameters actually present in the request (empty list when none).
 * Availability/status rules are unchanged (active products only, same
 * stock gate). Each result still carries a `match` object (search
 * only, existing envelope), but it is RESERVED and empty in v1:
 * `{"reasons": []}` — no matched_* keys and no reason is ever claimed
 * from a retired field. The frontend must not render match reasons
 * (or any "matched because…" UI) from it: there are none to render.
 *
 * Result ordering is explicit and deterministic (Brand seq 926).
 * The actual ORDER BY per `sort` value, always ending in the `id`
 * tiebreaker so pagination is stable (no duplicates/drops between
 * pages when the primary key ties):
 *   relevance (default)  ORDER BY sort_order ASC, id ASC
 *   price_asc            ORDER BY (SELECT MIN(price) FROM
 *                          product_variants WHERE
 *                          product_variants.product_id = products.id
 *                          AND product_variants.status = 'active') ASC,
 *                          id ASC
 *   price_desc           same MIN(price) subquery DESC, id ASC
 *   newest               ORDER BY created_at DESC, id ASC
 * `id` is ascending in every mode, including the DESC modes. No
 * ordering term references fragrance_family, intensity, or
 * occasion_tags — retired fields cannot affect order, directly or as
 * a tiebreaker. Note `relevance` is a legacy sort name, not scored
 * relevance: with no confirmed finder fields there is nothing to
 * score on in v1, so it is the editorial sort_order, then id.
 * Frontend naming rule (explicit, Brand seq 932): the frontend
 * must NOT label this default ordering "relevance" in the UI (nor
 * «الأكثر صلة» / "best match" / any wording implying a computed or
 * personalised ranking) — `relevance` is only the legacy API wire
 * value, never UI copy. The UI label must say it is editorial
 * sort_order ordering (e.g. «ترتيب المحرر» / "Editor's order").
 * For the price modes a product with no active variant has a NULL subquery
 * value; its placement follows the database's NULL ordering, and
 * the final id term still makes the total order deterministic.
 *
 * Availability filter uses stock_quantity (display-level); checkout still
 * re-checks reservable quantity under a row lock, so a just-reserved last
 * unit can appear in_stock here and still fail checkout honestly.
 */
class ProductSearchController extends Controller
{
    public function index(SearchProductsRequest $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);
        $validated = $request->validated();
        $q = trim((string) ($validated['q'] ?? ''));

        $query = Product::query()
            ->where('status', 'active')
            ->with(['activeVariants', 'translations', 'collections']);

        if ($q !== '') {
            $like = '%'.$this->escapeLike($q).'%';
            $query->where(function (Builder $inner) use ($like) {
                foreach (['name_ar', 'name_en', 'description_ar', 'description_en', 'slug'] as $column) {
                    $inner->orWhereRaw("products.{$column} LIKE ? ESCAPE '!'", [$like]);
                }
                $inner->orWhereHas('translations', function (Builder $t) use ($like) {
                    $t->where(function (Builder $w) use ($like) {
                        foreach (['name', 'description', 'notes'] as $column) {
                            $w->orWhereRaw("product_translations.{$column} LIKE ? ESCAPE '!'", [$like]);
                        }
                    });
                });
                $inner->orWhereHas('activeVariants', function (Builder $v) use ($like) {
                    $v->where(function (Builder $w) use ($like) {
                        foreach (['sku', 'label_ar', 'label_en'] as $column) {
                            $w->orWhereRaw("product_variants.{$column} LIKE ? ESCAPE '!'", [$like]);
                        }
                    });
                });
            });
        }

        // Search results carry the (now honestly empty) match object;
        // product list/detail never claim a match. Retired finder
        // parameters are not read here at all — they are only named
        // back in meta.ignored_params below.
        $request->attributes->set('savera_search_match', true);

        if (! empty($validated['collection'])) {
            $slug = $validated['collection'];
            $query->whereHas('collections', fn (Builder $c) => $c
                ->where('collections.slug', $slug)
                ->where('collections.status', 'active'));
        }

        $availability = $validated['availability'] ?? 'all';
        $minPrice = $validated['min_price'] ?? null;
        $maxPrice = $validated['max_price'] ?? null;
        $priceBounds = function (Builder $v) use ($minPrice, $maxPrice) {
            if ($minPrice !== null) {
                $v->where('price', '>=', $minPrice);
            }
            if ($maxPrice !== null) {
                $v->where('price', '<=', $maxPrice);
            }
        };
        if ($availability === 'in_stock') {
            $query->whereHas('activeVariants', function (Builder $v) use ($priceBounds) {
                $v->where('stock_quantity', '>', 0);
                $priceBounds($v);
            });
        } elseif ($availability === 'out_of_stock') {
            // Has an active variant in the price range, and no in-stock
            // active variant in that range.
            $query->whereHas('activeVariants', $priceBounds)
                ->whereDoesntHave('activeVariants', function (Builder $v) use ($priceBounds) {
                    $v->where('stock_quantity', '>', 0);
                    $priceBounds($v);
                });
        } elseif ($minPrice !== null || $maxPrice !== null) {
            $query->whereHas('activeVariants', $priceBounds);
        }

        // Explicit deterministic ordering (see class docblock for the
        // full ORDER BY per sort mode). No term below may reference a
        // retired finder field (fragrance_family / intensity /
        // occasion_tags); the unconditional final id tiebreaker after
        // this match is what makes pagination stable under ties.
        match ($validated['sort'] ?? 'relevance') {
            'price_asc' => $query->orderBy(
                \App\Models\ProductVariant::query()->selectRaw('MIN(price)')
                    ->whereColumn('product_variants.product_id', 'products.id')
                    ->where('product_variants.status', 'active')
            ),
            'price_desc' => $query->orderByDesc(
                \App\Models\ProductVariant::query()->selectRaw('MIN(price)')
                    ->whereColumn('product_variants.product_id', 'products.id')
                    ->where('product_variants.status', 'active')
            ),
            'newest' => $query->orderByDesc('created_at'),
            default => $query->orderBy('sort_order'),
        };
        $query->orderBy('id');

        $paginator = $query->paginate((int) ($validated['per_page'] ?? 12));

        return response()->json([
            'data' => ProductResource::collection($paginator->items())->resolve($request),
            'locale' => $locale,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                // Retired finder parameters actually received and
                // ignored (visible ignoring, Brand seq 916); [] when
                // the request sent none of them. Only the five known
                // retired names are ever listed — an unknown parameter
                // (e.g. ?foo=1) is not reported here.
                'ignored_params' => $request->ignoredRetiredParams(),
            ],
        ]);
    }

    /** User input must not act as LIKE wildcards (% and _ are literal). */
    private function escapeLike(string $value): string
    {
        // '!' escape char: portable across MySQL/SQLite/PostgreSQL,
        // unlike backslash whose string-literal meaning differs per driver.
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
