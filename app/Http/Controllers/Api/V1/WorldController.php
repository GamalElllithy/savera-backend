<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\WorldResource;
use App\Models\World;
use App\Services\LocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public worlds (Brand seq 901): editorial discovery, separate from
 * collections (commercial grouping/offers). Only publicly visible worlds
 * are served — published AND both titles present AND hero image
 * documented with alt text in both languages AND holding at least
 * one active product (World::scopePubliclyVisible). Draft, empty,
 * undocumented, and missing worlds are the same 404 — there is no
 * pre-publish/editorial preview in v1 (an admin preview button comes
 * with the admin slice, not here) — and an empty
 * catalogue is a valid 200 with data: [] — worlds are never seeded and
 * no product assignment is invented. Writes are admin-only (Filament +
 * WorldRequest); there is deliberately no public write route.
 */
class WorldController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $worlds = World::query()
            ->publiclyVisible()
            ->withCount(['activeProducts'])
            // sort_order, then id as the final deterministic tiebreaker.
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        return response()->json([
            'data' => WorldResource::collection($worlds)->resolve($request),
            'locale' => $locale,
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $world = World::query()
            ->where('slug', $slug)
            ->publiclyVisible()
            ->with(['activeProducts' => fn ($q) => $q->with(['activeVariants', 'translations'])])
            ->withCount(['activeProducts'])
            ->first();
        if ($world === null) {
            throw new SaveraApiException('NOT_FOUND', 'العالم ده مش موجود.', 404);
        }

        return response()->json([
            'data' => (new WorldResource($world))->resolve($request),
            'locale' => $locale,
        ]);
    }
}
