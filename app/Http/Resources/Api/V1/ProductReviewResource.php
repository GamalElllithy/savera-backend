<?php

namespace App\Http\Resources\Api\V1;

use App\Services\LocaleResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public review shape (approved reviews only — enforced by the query,
 * not by hiding fields here). author_email, moderation data, and the
 * evidence order id never leave the server.
 */
class ProductReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = LocaleResolver::current($request);

        return [
            'id' => $this->id,
            'author_name' => $this->author_name,
            'rating' => (int) $this->rating,
            'locale' => $this->locale,
            'title' => $this->localized('title', $locale),
            'title_ar' => $this->title_ar,
            'title_en' => $this->title_en,
            'body' => $this->localized('body', $locale),
            'body_ar' => $this->body_ar,
            'body_en' => $this->body_en,
            'verified_purchase' => (bool) $this->verified_purchase,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
