<?php

namespace App\Http\Resources\Api\V1;

use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public world payload. Hero source/licence are exposed on purpose: the
 * documentation that makes the image publishable is also the credit the
 * licence may require, so the frontend can render it. No status field —
 * anything served here is publicly visible by construction
 * (World::scopePubliclyVisible). Products reuse ProductResource
 * unchanged; a world adds no price, offer, or fragrance-family claim.
 */
class WorldResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = LocaleResolver::current($request);

        return [
            'slug' => $this->slug,
            'locale' => $locale,
            'title' => $this->localized('title', $locale),
            'title_ar' => $this->title_ar,
            'title_en' => $this->title_en,
            'description' => $this->localized('description', $locale),
            'description_ar' => $this->description_ar,
            'description_en' => $this->description_en,
            'hero_image_url' => $this->hero_image_url,
            'hero_image_source' => $this->hero_image_source,
            'hero_image_licence' => $this->hero_image_licence,
            // Alt text is exact-locale (both languages are mandatory
            // to publish; no cross-language fallback), like the title.
            'hero_image_alt' => $this->localized('hero_image_alt', $locale),
            'hero_image_alt_ar' => $this->hero_image_alt_ar,
            'hero_image_alt_en' => $this->hero_image_alt_en,
            'sort_order' => $this->sort_order,
            'products_count' => $this->when(
                isset($this->active_products_count),
                fn () => (int) $this->active_products_count
            ),
            'products' => $this->whenLoaded('activeProducts', fn () => ProductResource::collection($this->activeProducts)->resolve($request)),
        ];
    }
}
