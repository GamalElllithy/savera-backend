<?php

namespace Tests\Feature\Savera;

use App\Http\Requests\Api\V1\CollectionRequest;
use App\Models\Collection;
use App\Models\ProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * PHASE 05: collections, product translations/locale, search.
 * Defined-not-run locally (no PHP in the authoring environment);
 * run on Jody/CI MySQL before any gate claim.
 */
class Phase05CollectionsSearchTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function makeCollection(array $overrides = []): Collection
    {
        return Collection::query()->create(array_merge([
            'slug' => 'fixture-'.Str::random(6),
            'name_ar' => 'مجموعة تجريبية',
            'name_en' => 'Fixture Collection',
            'status' => 'active',
        ], $overrides));
    }

    public function test_collections_index_empty_is_200_empty_array(): void
    {
        // Pin locale: test client Accept-Language is en by default.
        $this->getJson('/api/v1/collections?locale=ar')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('locale', 'ar');
    }

    public function test_collections_index_only_active_with_counts_and_locale(): void
    {
        $active = $this->makeCollection();
        $this->makeCollection(['status' => 'draft']);
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $active->products()->attach($product->id);
        $inactive = $this->makeProduct(['status' => 'disabled']);
        $active->products()->attach($inactive->id);

        $this->getJson('/api/v1/collections?locale=en')
            ->assertOk()
            ->assertJsonPath('locale', 'en')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $active->slug)
            ->assertJsonPath('data.0.name', 'Fixture Collection')
            ->assertJsonPath('data.0.products_count', 1);
    }

    public function test_collection_show_lists_only_active_products_in_pivot_order(): void
    {
        $collection = $this->makeCollection();
        $first = $this->makeProduct(['name_ar' => 'الأول']);
        $second = $this->makeProduct(['name_ar' => 'الثاني']);
        $hidden = $this->makeProduct(['status' => 'draft']);
        foreach ([$first, $second, $hidden] as $p) {
            $this->makeVariant($p);
        }
        $collection->products()->attach($second->id, ['sort_order' => 2]);
        $collection->products()->attach($first->id, ['sort_order' => 1]);
        $collection->products()->attach($hidden->id, ['sort_order' => 0]);

        $this->getJson("/api/v1/collections/{$collection->slug}")
            ->assertOk()
            ->assertJsonCount(2, 'data.products')
            ->assertJsonPath('data.products.0.slug', $first->slug)
            ->assertJsonPath('data.products.1.slug', $second->slug);
    }

    public function test_collection_draft_and_missing_are_same_404(): void
    {
        $draft = $this->makeCollection(['status' => 'draft']);

        $this->getJson("/api/v1/collections/{$draft->slug}")
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson('/api/v1/collections/does-not-exist')
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_collection_name_falls_back_to_arabic_when_english_missing(): void
    {
        $collection = $this->makeCollection(['name_en' => null]);

        $this->getJson("/api/v1/collections/{$collection->slug}?locale=en")
            ->assertOk()
            ->assertJsonPath('data.name', 'مجموعة تجريبية')
            ->assertJsonPath('data.name_en', null);
    }

    public function test_collection_admin_request_rules_reject_bad_and_duplicate_slug(): void
    {
        $existing = $this->makeCollection(['slug' => 'taken-slug']);
        $request = new CollectionRequest;

        $validator = Validator::make(
            ['slug' => 'Bad Slug!', 'name_ar' => 'x'],
            $request->rules()
        );
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('slug', $validator->errors()->toArray());

        $validator = Validator::make(
            ['slug' => 'taken-slug', 'name_ar' => 'x'],
            $request->rules()
        );
        $this->assertTrue($validator->fails());

        $validator = Validator::make(
            ['slug' => 'fine-slug', 'name_ar' => 'x', 'status' => 'active'],
            $request->rules()
        );
        $this->assertTrue($validator->passes());
    }

    public function test_collection_admin_request_authorize_admin_only(): void
    {
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('customer');

        $asAdmin = CollectionRequest::create('/admin/collections', 'POST');
        $asAdmin->setUserResolver(fn () => $admin);
        $this->assertTrue($asAdmin->authorize());

        $asCustomer = CollectionRequest::create('/admin/collections', 'POST');
        $asCustomer->setUserResolver(fn () => $customer);
        $this->assertFalse($asCustomer->authorize());
    }

    public function test_product_locale_query_header_and_accept_language_precedence(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);

        $this->getJson("/api/v1/products/{$product->slug}?locale=en")
            ->assertOk()->assertJsonPath('data.name', 'Fixture Perfume')
            ->assertJsonPath('data.locale', 'en');

        $this->withHeader('X-Locale', 'en')
            ->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()->assertJsonPath('data.locale', 'en');

        $this->withHeader('Accept-Language', 'en-US,en;q=0.9')
            ->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()->assertJsonPath('data.locale', 'en');

        // Query beats header.
        $this->withHeader('X-Locale', 'en')
            ->getJson("/api/v1/products/{$product->slug}?locale=ar")
            ->assertOk()->assertJsonPath('data.locale', 'ar')
            ->assertJsonPath('data.name', 'عطر تجريبي');
    }

    public function test_explicit_invalid_locale_is_422_not_silent_fallback(): void
    {
        $this->getJson('/api/v1/products?locale=fr')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_LOCALE');
    }

    public function test_unsupported_accept_language_falls_back_to_arabic_default(): void
    {
        $this->withHeader('Accept-Language', 'fr-FR,fr;q=0.9')
            ->getJson('/api/v1/products')
            ->assertOk()->assertJsonPath('locale', 'ar');
    }

    public function test_translation_overrides_legacy_and_missing_locale_falls_back(): void
    {
        $product = $this->makeProduct(['name_en' => null, 'description_en' => null]);
        $this->makeVariant($product);
        ProductTranslation::query()->create([
            'product_id' => $product->id, 'locale' => 'en',
            'name' => null, 'notes' => 'Fixture notes only',
        ]);

        // en name missing everywhere in en -> Arabic legacy name;
        // en notes present -> served; legacy keys unchanged.
        $this->getJson("/api/v1/products/{$product->slug}?locale=en")
            ->assertOk()
            ->assertJsonPath('data.name', 'عطر تجريبي')
            ->assertJsonPath('data.name_ar', 'عطر تجريبي')
            ->assertJsonPath('data.name_en', null)
            ->assertJsonPath('data.notes', 'Fixture notes only');

        ProductTranslation::query()->where('product_id', $product->id)
            ->where('locale', 'en')->update(['name' => 'Translated Name']);
        $this->getJson("/api/v1/products/{$product->slug}?locale=en")
            ->assertOk()->assertJsonPath('data.name', 'Translated Name');
    }

    public function test_search_matches_arabic_english_notes_and_sku(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, ['sku' => 'FIXTURE-SKU-1']);
        ProductTranslation::query()->create([
            'product_id' => $product->id, 'locale' => 'ar',
            'name' => 'عطر تجريبي', 'notes' => 'مسك تجريبي',
        ]);
        // description_ar must also differ: makeProduct's default
        // 'وصف تجريبي' itself matches the 'تجريبي' search term
        // (search covers description_ar), which made total 2.
        $other = $this->makeProduct([
            'name_ar' => 'منتج آخر', 'name_en' => 'Other Thing',
            'description_ar' => 'وصف آخر مختلف',
        ]);
        $this->makeVariant($other);

        foreach (['تجريبي', 'Fixture Perfume', 'مسك', 'FIXTURE-SKU-1'] as $term) {
            $this->getJson('/api/v1/search?q='.urlencode($term))
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.slug', $product->slug);
        }
    }

    public function test_search_empty_result_is_honest_and_wildcards_are_literal(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);

        $this->getJson('/api/v1/search?q='.urlencode('لا يوجد هذا أبدًا'))
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);

        // % must not act as a LIKE wildcard matching everything.
        $this->getJson('/api/v1/search?q='.urlencode('%'))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_search_filters_collection_availability_and_price(): void
    {
        $collection = $this->makeCollection();
        $inStock = $this->makeProduct();
        $this->makeVariant($inStock, ['price' => '200.00', 'stock_quantity' => 5]);
        $collection->products()->attach($inStock->id);

        $outOfStock = $this->makeProduct();
        $this->makeVariant($outOfStock, ['price' => '900.00', 'stock_quantity' => 0]);
        $collection->products()->attach($outOfStock->id);

        $outside = $this->makeProduct();
        $this->makeVariant($outside, ['price' => '200.00', 'stock_quantity' => 5]);

        $this->getJson("/api/v1/search?collection={$collection->slug}")
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("/api/v1/search?collection={$collection->slug}&availability=in_stock")
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', $inStock->slug);
        $this->getJson("/api/v1/search?collection={$collection->slug}&availability=out_of_stock")
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', $outOfStock->slug);
        $this->getJson('/api/v1/search?min_price=500&max_price=1000')
            ->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', $outOfStock->slug);
        $this->getJson('/api/v1/search?collection=unknown-slug')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_search_sort_price_and_pagination_meta(): void
    {
        foreach (['300.00', '100.00', '200.00'] as $price) {
            $p = $this->makeProduct();
            $this->makeVariant($p, ['price' => $price]);
        }

        $response = $this->getJson('/api/v1/search?sort=price_asc&per_page=2&page=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonCount(2, 'data');
        $this->assertSame('100.00', $response->json('data.0.variants.0.price'));

        $this->getJson('/api/v1/search?sort=price_desc&per_page=1')
            ->assertOk()->assertJsonPath('data.0.variants.0.price', '300.00');
    }

    public function test_search_validation_rejects_inverted_price_and_bad_filters(): void
    {
        $this->getJson('/api/v1/search?min_price=500&max_price=100')
            ->assertStatus(422)->assertJsonValidationErrors(['max_price']);
        $this->getJson('/api/v1/search?availability=maybe')
            ->assertStatus(422)->assertJsonValidationErrors(['availability']);
        $this->getJson('/api/v1/search?per_page=500')
            ->assertStatus(422)->assertJsonValidationErrors(['per_page']);
    }
}
