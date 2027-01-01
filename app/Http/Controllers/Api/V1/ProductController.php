<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ProductResource;
use App\Models\Product;
use App\Services\JsonLdBuilder;
use App\Services\LocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(private JsonLdBuilder $jsonLd) {}

    /** Empty catalogue is a valid 200 with data: [] (AC-API-01). */
    public function index(Request $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $products = Product::query()
            ->where('status', 'active')
            ->with(['activeVariants', 'translations', 'collections'])
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        return response()->json([
            'data' => ProductResource::collection($products)->resolve($request),
            'locale' => $locale,
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $product = Product::query()->where('slug', $slug)->where('status', 'active')
            ->with(['activeVariants', 'translations', 'collections'])->first();
        if ($product === null) {
            throw new SaveraApiException('NOT_FOUND', 'المنتج ده مش موجود.', 404);
        }

        return response()->json([
            'data' => (new ProductResource($product))->resolve($request),
            'locale' => $locale,
            'seo' => $this->jsonLd->seoHead($product),
            'json_ld' => [
                $this->jsonLd->product($product),
                $this->jsonLd->breadcrumb($product),
            ],
        ]);
    }
}
