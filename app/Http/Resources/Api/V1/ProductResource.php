<?php

namespace App\Http\Resources\Api\V1;

use App\Services\LocaleResolver;
use App\Services\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Product shape for PHASE 04+. Backward compatible: name_ar/name_en/
 * description_ar/image_url/variants keep their existing keys and types.
 * Added: locale, localized name/description/notes (fallback chain in
 * Product::localized()), description_en, collections when loaded.
 * All three finder fields — fragrance_family (Brand seq 906),
 * intensity and occasion_tags (same rule, Brand seq 916) — are
 * retired from the public contract for v1 and are deliberately
 * ABSENT from this payload, not even as null, because their values
 * are client-pending and unconfirmed: none of them may appear as a
 * product fact/claim or a navigation option until confirmed from a
 * real source. The columns/enums remain internal pending data only.
 * In search responses only, a `match` object is still present
 * (existing envelope; see ProductSearchController, which sets the
 * savera_search_match request attribute), but no confirmed finder
 * basis remains, so it is honestly empty: `{"reasons": []}` — no
 * matched_* keys, and no reason is claimed from a retired field.
 * Product list/detail never carry `match` at all.
 * Money stays a normalized decimal string, never a float.
 */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = LocaleResolver::current($request);

        return [
            'slug' => $this->slug,
            'locale' => $locale,
            'name' => $this->localized('name', $locale),
            'name_ar' => $this->name_ar,
            'name_en' => $this->name_en,
            'description' => $this->localized('description', $locale),
            'description_ar' => $this->description_ar,
            'description_en' => $this->description_en,
            // Fragrance notes from product_translations, locale-aware:
            // translation[locale] -> translation[other locale] -> null
            // (Product::localized(); there is no legacy notes column).
            // Null until the client supplies real notes — the frontend
            // shows «النوتات قيد التسجيل», never invented notes.
            'notes' => $this->localized('notes', $locale),
            // No fragrance_family / intensity / occasion_tags keys at
            // all (all three retired for v1, see above) — not even
            // null, in list/detail/search/world-embedded payloads.
            'match' => $this->when(
                $request->attributes->has('savera_search_match'),
                fn () => $this->matchReasons()
            ),
            'image_url' => $this->image_url,
            'collections' => $this->whenLoaded('collections', fn () => $this->collections
                ->filter(fn ($c) => $c->isActive())
                ->map(fn ($c) => [
                    'slug' => $c->slug,
                    'name' => $c->localized('name', $locale),
                ])->values()),
            'variants' => $this->whenLoaded('activeVariants', fn () => $this->activeVariants
                ->map(fn ($v) => [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'label_ar' => $v->label_ar,
                    'label_en' => $v->label_en,
                    'size_ml' => $v->size_ml,
                    'price' => Money::normalize((string) $v->price),
                    'currency' => $v->currency,
                    'available_quantity' => $v->availableQuantity(),
                    'in_stock' => $v->availableQuantity() > 0,
                ])->values()),
        ];
    }

    /**
     * Match object for search results. Every finder field that could
     * ground a reason (fragrance_family, intensity, occasion_tags) is
     * retired for v1 as client-pending/unconfirmed, so there is no
     * confirmed basis for any claim: reasons stay honestly empty and
     * there are no matched_* keys. Kept (rather than dropping `match`
     * from search) to preserve the existing search envelope.
     *
     * @return array{reasons: list<string>}
     */
    private function matchReasons(): array
    {
        return ['reasons' => []];
    }
}
