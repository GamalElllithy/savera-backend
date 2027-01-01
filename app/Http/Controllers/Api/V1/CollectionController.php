<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CollectionResource;
use App\Models\Collection;
use App\Services\LocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public collections (PHASE 05). Only active collections are visible;
 * draft/disabled/missing are the same 404. An empty catalogue is a valid
 * 200 with data: [] — collections are never seeded with invented names.
 */
class CollectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $collections = Collection::query()
            ->where('status', 'active')
            ->withCount(['activeProducts'])
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        return response()->json([
            'data' => CollectionResource::collection($collections)->resolve($request),
            'locale' => $locale,
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $collection = Collection::query()
            ->where('slug', $slug)
            ->where('status', 'active')
            ->with(['activeProducts' => fn ($q) => $q->with(['activeVariants', 'translations'])])
            ->withCount(['activeProducts'])
            ->first();
        if ($collection === null) {
            throw new SaveraApiException('NOT_FOUND', 'المجموعة دي مش موجودة.', 404);
        }

        return response()->json([
            'data' => (new CollectionResource($collection))->resolve($request),
            'locale' => $locale,
        ]);
    }
}
