<?php

namespace App\Http\Resources\Api\V1;

use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class JournalCategoryResource extends JsonResource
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
            'sort_order' => $this->sort_order,
            'articles_count' => $this->when(
                isset($this->published_articles_count),
                fn () => (int) $this->published_articles_count
            ),
        ];
    }
}
