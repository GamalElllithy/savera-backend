<?php

namespace App\Services;

use App\Models\Product;

/**
 * Server-generated structured data (spec §8, AC-SEO-03). The price inside
 * JSON-LD is read from the database at request time — a hand-written price
 * anywhere in markup is a defect.
 */
class JsonLdBuilder
{
    public function product(Product $product): array
    {
        $variants = $product->activeVariants()->get();
        $offers = $variants->map(fn ($variant) => [
            '@type' => 'Offer',
            'sku' => $variant->sku,
            'priceCurrency' => $variant->currency,
            'price' => Money::normalize((string) $variant->price),
            'availability' => $variant->availableQuantity() > 0
                ? 'https://schema.org/InStock'
                : 'https://schema.org/OutOfStock',
            'url' => $this->productUrl($product),
        ])->all();

        $jsonLd = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $product->name_ar,
            'description' => $product->seo_description ?? $product->description_ar,
            'url' => $this->productUrl($product),
            'offers' => count($offers) === 1 ? $offers[0] : $offers,
        ];
        if ($product->image_url !== null) {
            $jsonLd['image'] = $product->image_url;
        }

        return $jsonLd;
    }

    public function breadcrumb(Product $product): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => [
                ['@type' => 'ListItem', 'position' => 1, 'name' => 'الرئيسية', 'item' => url('/')],
                ['@type' => 'ListItem', 'position' => 2, 'name' => $product->name_ar, 'item' => $this->productUrl($product)],
            ],
        ];
    }

    public function productUrl(Product $product): string
    {
        $pattern = (string) config('savera.product_url_pattern', '/products/{slug}');

        return url(str_replace('{slug}', $product->slug, $pattern));
    }

    /** SEO head payload: unique title/description, canonical, OG (AC-SEO-01/02/04). */
    public function seoHead(Product $product): array
    {
        return [
            'title' => $product->seo_title ?? $product->name_ar,
            'description' => $product->seo_description ?? $product->description_ar,
            'canonical' => $this->productUrl($product),
            'open_graph' => [
                'title' => $product->seo_title ?? $product->name_ar,
                'description' => $product->seo_description ?? $product->description_ar,
                'url' => $this->productUrl($product),
                'type' => 'product',
                // 1200x630 asset supplied by the brand; null until it exists.
                'image' => $product->og_image_url,
                'image_width' => $product->og_image_url !== null ? 1200 : null,
                'image_height' => $product->og_image_url !== null ? 630 : null,
            ],
        ];
    }
}
