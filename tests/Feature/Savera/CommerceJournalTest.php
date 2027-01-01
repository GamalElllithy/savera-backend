<?php

namespace Tests\Feature\Savera;

use App\Http\Requests\Api\V1\JournalArticleRequest;
use App\Http\Requests\Api\V1\JournalCategoryRequest;
use App\Models\JournalArticle;
use App\Models\JournalCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Commerce slice — journal articles/categories. Public API is
 * published/active only; drafts and future-scheduled articles are
 * invisible; admin writes are admin-only. Nothing is seeded.
 *
 * Defined-not-run locally (no PHP in the authoring environment). All
 * article/category copy below is TEST FIXTURE content.
 */
class CommerceJournalTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function makeCategory(array $overrides = []): JournalCategory
    {
        return JournalCategory::query()->create(array_merge([
            'slug' => 'fixture-category',
            'name_ar' => 'تصنيف تجريبي',
            'name_en' => 'Fixture Category',
            'status' => 'active',
            'sort_order' => 1,
        ], $overrides));
    }

    private function makeArticle(array $overrides = []): JournalArticle
    {
        return JournalArticle::query()->create(array_merge([
            'slug' => 'fixture-article',
            'title_ar' => 'مقال تجريبي',
            'title_en' => 'Fixture Article',
            'excerpt_ar' => 'مختصر تجريبي',
            'body_ar' => 'محتوى المقال التجريبي.',
            'body_en' => 'Fixture article body.',
            'status' => 'published',
            'published_at' => now()->subDay(),
        ], $overrides));
    }

    public function test_empty_journal_is_honest_empty(): void
    {
        $this->getJson('/api/v1/journal/categories')->assertOk()
            ->assertJsonPath('data', []);
        $this->getJson('/api/v1/journal/articles')->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    }

    public function test_only_active_categories_and_published_articles_are_public(): void
    {
        $active = $this->makeCategory();
        $this->makeCategory(['slug' => 'draft-cat', 'status' => 'draft']);
        $this->makeArticle(['category_id' => $active->id]);
        $this->makeArticle(['slug' => 'draft-article', 'status' => 'draft']);
        $this->makeArticle(['slug' => 'archived-article', 'status' => 'archived']);
        $this->makeArticle(['slug' => 'future-article',
            'published_at' => now()->addWeek()]);

        $categories = $this->getJson('/api/v1/journal/categories')->assertOk()->json('data');
        $this->assertCount(1, $categories);
        $this->assertSame(1, $categories[0]['articles_count']);

        $articles = $this->getJson('/api/v1/journal/articles')->assertOk()->json('data');
        $this->assertCount(1, $articles);
        $this->assertSame('fixture-article', $articles[0]['slug']);
        $this->assertArrayNotHasKey('body_ar', $articles[0], 'body is detail-only');

        foreach (['draft-article', 'archived-article', 'future-article', 'missing'] as $slug) {
            $this->getJson("/api/v1/journal/articles/{$slug}")->assertStatus(404);
        }
    }

    public function test_article_detail_locale_fallback_and_category(): void
    {
        $category = $this->makeCategory();
        $this->makeArticle(['category_id' => $category->id, 'title_en' => null, 'body_en' => null]);

        $data = $this->getJson('/api/v1/journal/articles/fixture-article?locale=en')
            ->assertOk()->json('data');

        $this->assertSame('en', $data['locale']);
        $this->assertSame('مقال تجريبي', $data['title'], 'falls back to ar, never blank');
        $this->assertSame('محتوى المقال التجريبي.', $data['body']);
        $this->assertSame('fixture-category', $data['category']['slug']);
    }

    public function test_category_filter_and_unknown_category_empty(): void
    {
        $category = $this->makeCategory();
        $this->makeArticle(['category_id' => $category->id]);
        $this->makeArticle(['slug' => 'uncategorised']);

        $filtered = $this->getJson('/api/v1/journal/articles?category=fixture-category')
            ->assertOk()->json('data');
        $this->assertCount(1, $filtered);

        $unknown = $this->getJson('/api/v1/journal/articles?category=nope')
            ->assertOk()->json();
        $this->assertSame([], $unknown['data']);
        $this->assertSame(0, $unknown['meta']['total']);
    }

    public function test_invalid_locale_is_422_not_silent_fallback(): void
    {
        $this->getJson('/api/v1/journal/articles?locale=fr')->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_LOCALE');
    }

    public function test_admin_requests_are_admin_only(): void
    {
        foreach ([new JournalArticleRequest(), new JournalCategoryRequest()] as $request) {
            $request->setUserResolver(fn () => null);
            $this->assertFalse($request->authorize(), 'guest');
            $request->setUserResolver(fn () => $this->makeUser('customer'));
            $this->assertFalse($request->authorize(), 'customer');
            $request->setUserResolver(fn () => $this->makeUser('staff'));
            $this->assertFalse($request->authorize(), 'staff');
            $request->setUserResolver(fn () => $this->makeUser('admin'));
            $this->assertTrue($request->authorize(), 'admin');
        }
    }

    public function test_article_validation_slug_status_and_published_body(): void
    {
        $request = new JournalArticleRequest();
        $request->merge(['status' => 'published']);
        $validator = Validator::make([
            'slug' => 'Bad Slug!',
            'title_ar' => 'عنوان',
            'status' => 'live',
        ], $request->rules());
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('slug', $validator->errors()->toArray());
        $this->assertArrayHasKey('status', $validator->errors()->toArray());

        // Publishing without any body is refused by the after-validator.
        $request = new JournalArticleRequest();
        $request->merge(['status' => 'published']);
        $validator = Validator::make([
            'slug' => 'ok-slug', 'title_ar' => 'عنوان', 'status' => 'published',
        ], $request->rules());
        $request->withValidator($validator);
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('body_ar', $validator->errors()->toArray());
    }

    public function test_no_public_write_route_for_journal(): void
    {
        $this->postJson('/api/v1/journal/articles', ['title_ar' => 'x'])
            ->assertStatus(405);
        $this->postJson('/api/v1/journal/categories', ['name_ar' => 'x'])
            ->assertStatus(405);
        $this->assertDatabaseCount('journal_articles', 0);
    }
}
