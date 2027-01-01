<?php

namespace App\Http\Resources\Api\V1;

use App\Services\LocaleResolver;
use App\Services\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Wishlist entry with an honest availability flag: a soft-deleted or
 * disabled product/variant stays listed with is_available=false so the
 * customer can remove it, instead of vanishing silently.
 */
class WishlistItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = LocaleResolver::current($request);
        $product = $this->product;
        $variant = $this->variant;

        return [
            'id' => $this->id,
            'locale' => $locale,
            'is_available' => $this->isAvailable(),
            'product' => $product === null ? null : [
                'id' => $product->id,
                'slug' => $product->slug,
                'name' => $product->localized('name', $locale),
                'name_ar' => $product->name_ar,
                'name_en' => $product->name_en,
                'image_url' => $product->image_url,
            ],
            'variant' => $variant === null ? null : [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'label_ar' => $variant->label_ar,
                'label_en' => $variant->label_en,
                'size_ml' => $variant->size_ml,
                'price' => Money::normalize((string) $variant->price),
                'currency' => $variant->currency,
                'in_stock' => $variant->availableQuantity() > 0,
            ],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
