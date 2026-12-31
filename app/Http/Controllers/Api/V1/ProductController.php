<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\JsonLdBuilder;
use App\Services\Money;
use Illuminate\Http\JsonResponse;

class ProductController extends Controller
{
    public function __construct(private JsonLdBuilder $jsonLd) {}

    /** Empty catalogue is a valid 200 with data: [] (AC-API-01). */
    public function index(): JsonResponse
    {
        $products = Product::query()
            ->where('status', 'active')
            ->with(['activeVariants'])
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            ->map(fn (Product $p) => $this->present($p));

        return response()->json(['data' => $products->values()]);
    }

    public function show(string $slug): JsonResponse
    {
        $product = Product::query()->where('slug', $slug)->where('status', 'active')
            ->with('activeVariants')->first();
        if ($product === null) {
            throw new SaveraApiException('NOT_FOUND', 'المنتج ده مش موجود.', 404);
        }

        return response()->json([
            'data' => $this->present($product),
            'seo' => $this->jsonLd->seoHead($product),
            'json_ld' => [
                $this->jsonLd->product($product),
                $this->jsonLd->breadcrumb($product),
            ],
        ]);
    }

    private function present(Product $product): array
    {
        return [
            'slug' => $product->slug,
            'name_ar' => $product->name_ar,
            'name_en' => $product->name_en,
            'description_ar' => $product->description_ar,
            'image_url' => $product->image_url,
            'variants' => $product->activeVariants->map(fn ($v) => [
                'id' => $v->id,
                'sku' => $v->sku,
                'label_ar' => $v->label_ar,
                'label_en' => $v->label_en,
                'size_ml' => $v->size_ml,
                'price' => Money::normalize((string) $v->price),
                'currency' => $v->currency,
                'available_quantity' => $v->availableQuantity(),
                'in_stock' => $v->availableQuantity() > 0,
            ])->values(),
        ];
    }
}
