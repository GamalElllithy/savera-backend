<?php

namespace App\Http\Resources\Api\V1;

use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public article shape. Body fields are detail-only (the list carries
 * excerpts); status/author internals are not exposed — visibility was
 * already decided by the published() query.
 */
class JournalArticleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = LocaleResolver::current($request);
        $isDetail = $request->route()?->getActionMethod() === 'show';

        return [
            'slug' => $this->slug,
            'locale' => $locale,
            'title' => $this->localized('title', $locale),
            'title_ar' => $this->title_ar,
            'title_en' => $this->title_en,
            'excerpt' => $this->localized('excerpt', $locale),
            'excerpt_ar' => $this->excerpt_ar,
            'excerpt_en' => $this->excerpt_en,
            'body' => $this->when($isDetail, fn () => $this->localized('body', $locale)),
            'body_ar' => $this->when($isDetail, fn () => $this->body_ar),
            'body_en' => $this->when($isDetail, fn () => $this->body_en),
            'cover_image_url' => $this->cover_image_url,
            'featured' => (bool) $this->featured,
            'published_at' => $this->published_at?->toIso8601String(),
            'seo_title' => $this->seo_title,
            'seo_description' => $this->seo_description,
            'category' => $this->whenLoaded('category', fn () => $this->category !== null
                ? (new JournalCategoryResource($this->category))->resolve($request)
                : null),
        ];
    }
}
