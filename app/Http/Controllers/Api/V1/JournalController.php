<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\JournalArticleResource;
use App\Http\Resources\Api\V1\JournalCategoryResource;
use App\Models\JournalArticle;
use App\Models\JournalCategory;
use App\Services\LocaleResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public journal (commerce slice): active categories and published,
 * non-scheduled articles only. Draft/archived/future/missing articles
 * are the same 404; an unknown category filter is an honest empty list
 * (collection-slug convention), never an invented category. Writes are
 * admin-only (Filament + JournalArticleRequest/JournalCategoryRequest);
 * there is deliberately no public write route.
 */
class JournalController extends Controller
{
    public function categories(Request $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $categories = JournalCategory::query()
            ->where('status', 'active')
            ->withCount(['publishedArticles'])
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        return response()->json([
            'data' => JournalCategoryResource::collection($categories)->resolve($request),
            'locale' => $locale,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);
        $validated = $request->validate([
            'category' => ['sometimes', 'nullable', 'string', 'max:160'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $query = JournalArticle::query()
            ->published()
            ->with(['category' => fn ($q) => $q->where('status', 'active')]);

        if (! empty($validated['category'])) {
            $category = JournalCategory::query()
                ->where('slug', $validated['category'])
                ->where('status', 'active')
                ->first();
            if ($category === null) {
                return response()->json([
                    'data' => [],
                    'locale' => $locale,
                    'meta' => ['current_page' => 1,
                        'per_page' => (int) ($validated['per_page'] ?? 12),
                        'total' => 0, 'last_page' => 1],
                ]);
            }
            $query->where('category_id', $category->id);
        }

        $paginator = $query
            ->orderByDesc('featured')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate((int) ($validated['per_page'] ?? 12));

        return response()->json([
            'data' => JournalArticleResource::collection($paginator->items())->resolve($request),
            'locale' => $locale,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $slug): JsonResponse
    {
        $locale = LocaleResolver::resolve($request);

        $article = JournalArticle::query()
            ->published()
            ->where('slug', $slug)
            ->with(['category' => fn ($q) => $q->where('status', 'active')])
            ->first();
        if ($article === null) {
            throw new SaveraApiException('NOT_FOUND', 'المقال ده مش موجود.', 404);
        }

        return response()->json([
            'data' => (new JournalArticleResource($article))->resolve($request),
            'locale' => $locale,
        ]);
    }
}
