<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreProductReviewRequest;
use App\Http\Resources\Api\V1\ProductReviewResource;
use App\Models\Product;
use App\Models\ProductReview;
use App\Services\LocaleResolver;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Product reviews (commerce slice): public reads return approved
 * reviews only with an honest aggregate; submissions land in moderation
 * (pending) and are never published instantly; moderation is admin-only.
 * Hidden/draft products are the same 404 as missing, for reads and
 * writes alike.
 */
class ProductReviewController extends Controller
{
    public function __construct(private ReviewService $reviews) {}

    public function index(Request $request, string $slug): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);
        $validated = $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $product = $this->activeProduct($slug);

        $paginator = ProductReview::query()
            ->where('product_id', $product->id)
            ->where('status', 'approved')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 20));

        return response()->json([
            'data' => ProductReviewResource::collection($paginator->items())->resolve($request),
            'summary' => $this->reviews->summary($product),
            'locale' => $locale,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreProductReviewRequest $request, string $slug): JsonResponse
    {
        $product = $this->activeProduct($slug);
        $validated = $request->validated();

        $review = $this->reviews->submit(
            $product,
            [
                'author_name' => $validated['author_name'],
                'author_email' => $validated['author_email'] ?? null,
                'rating' => (int) $validated['rating'],
                'locale' => $validated['locale'] ?? 'ar',
                'title' => $validated['title'] ?? null,
                'body' => $validated['body'],
            ],
            $request->user(),
            $validated['order_public_id'] ?? null,
            $request->header('X-Order-Phone'),
        );

        return response()->json(['data' => [
            'id' => $review->id,
            'status' => $review->status,
            'verified_purchase' => (bool) $review->verified_purchase,
            'message_ar' => 'شكرًا، تقييمك وصل وهيظهر بعد المراجعة.',
        ]], 201);
    }

    /** Admin-only moderation (route behind account-auth: guest = 401). */
    public function moderate(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(ProductReview::STATUSES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        if ($user === null || ! $user->isAdmin()) {
            throw new SaveraApiException('FORBIDDEN', 'مراجعة التقييمات متاحة للإدارة بس.', 403);
        }

        $review = ProductReview::query()->find($id);
        if ($review === null) {
            throw new SaveraApiException('NOT_FOUND', 'التقييم ده مش موجود.', 404);
        }

        $review = $this->reviews->moderate($review, $validated['status'], $user, $validated['note'] ?? null);

        return response()->json(['data' => [
            'id' => $review->id,
            'status' => $review->status,
            'verified_purchase' => (bool) $review->verified_purchase,
            'moderated_at' => $review->moderated_at?->toIso8601String(),
        ]]);
    }

    private function activeProduct(string $slug): Product
    {
        $product = Product::query()
            ->where('slug', $slug)
            ->where('status', 'active')
            ->first();
        if ($product === null) {
            throw new SaveraApiException('NOT_FOUND', 'المنتج ده مش موجود.', 404);
        }

        return $product;
    }
}
