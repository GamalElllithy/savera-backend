<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreWishlistItemRequest;
use App\Http\Resources\Api\V1\WishlistItemResource;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Models\WishlistItem;
use App\Services\LocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Owner-scoped, variant-aware wishlist (PHASE 05/07). Adding is
 * idempotent: re-adding the same product+variant returns the existing
 * entry with 200 instead of duplicating or erroring (double-tap safe).
 * Only active products/variants can be added; entries that later become
 * unavailable stay listed with is_available=false.
 */
class WishlistController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);
        Gate::authorize('viewAny', WishlistItem::class);

        $items = WishlistItem::query()
            ->where('user_id', $request->user()->id)
            ->with(['product.translations', 'variant'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get();

        return response()->json([
            'data' => WishlistItemResource::collection($items)->resolve($request),
            'locale' => $locale,
        ]);
    }

    public function store(StoreWishlistItemRequest $request): JsonResponse
    {
        LocaleResolver::resolve($request);
        Gate::authorize('create', WishlistItem::class);
        $validated = $request->validated();
        $user = $request->user();

        $product = Product::query()->whereKey($validated['product_id'])->first();
        if ($product === null || ! $product->isActive()) {
            throw ValidationException::withMessages([
                'product_id' => ['المنتج ده مش متاح.'],
            ]);
        }

        $variantId = $validated['variant_id'] ?? null;
        if ($variantId !== null) {
            $variant = ProductVariant::query()->whereKey($variantId)->first();
            if ($variant === null || $variant->product_id !== $product->id || $variant->status !== 'active') {
                throw ValidationException::withMessages([
                    'variant_id' => ['الحجم ده مش متاح للمنتج ده.'],
                ]);
            }
        }

        [$item, $created] = DB::transaction(function () use ($user, $product, $variantId) {
            // Lock the user row so concurrent adds of the same entry
            // (incl. variant_id null, where the unique index cannot help)
            // serialise instead of duplicating.
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $existing = WishlistItem::query()
                ->where('user_id', $user->id)
                ->where('product_id', $product->id)
                ->when($variantId === null,
                    fn ($q) => $q->whereNull('variant_id'),
                    fn ($q) => $q->where('variant_id', $variantId))
                ->first();
            if ($existing !== null) {
                return [$existing, false];
            }

            return [WishlistItem::query()->create([
                'user_id' => $user->id,
                'product_id' => $product->id,
                'variant_id' => $variantId,
            ]), true];
        });

        $item->load(['product.translations', 'variant']);

        return response()->json([
            'data' => (new WishlistItemResource($item))->resolve($request),
        ], $created ? 201 : 200);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $item = WishlistItem::query()
            ->where('user_id', $request->user()->id)
            ->whereKey($id)
            ->first();
        if ($item === null) {
            throw new SaveraApiException('NOT_FOUND', 'العنصر ده مش موجود في المفضلة.', 404);
        }
        Gate::authorize('delete', $item);

        $item->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }
}
