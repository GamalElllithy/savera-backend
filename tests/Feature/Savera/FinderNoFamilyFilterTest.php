<?php

namespace Tests\Feature\Savera;

use App\Enums\FragranceFamily;
use App\Enums\Intensity;
use App\Enums\Occasion;
use App\Http\Requests\Api\V1\ProductFinderFieldsRequest;
use App\Http\Requests\Api\V1\SearchProductsRequest;
use App\Models\Product;
use App\Models\World;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Retire ALL THREE finder fields from public filtering for v1:
 * fragrance_family (Brand seq 906), then intensity and occasion_tags
 * by the same rule (Brand seq 916, lily, from Jody review 915).
 * (File/class name kept from the first slice; scope is now all three.)
 *
 * Binding contract under test:
 *  - None of the three is a finder filter or a navigation/facet
 *    option: passing `fragrance_family`/`family`, `intensity`, or
 *    `occasion`/`occasion_tags`, with a matching value, a
 *    non-matching value, conflicting values, an unknown value, or an
 *    empty value, must not filter, hide, or show any product, and
 *    must never be a 422.
 *  - Ignoring is visible: `meta.ignored_params` names the retired
 *    parameters actually present in the request, only those present.
 *  - None is a public product fact/claim: no public payload (list,
 *    detail, search, world-embedded products) carries any of the keys
 *    (not even null) or the recorded values, and search `match` is
 *    honestly empty (`{"reasons": []}`, no matched_* keys).
 *  - The fields themselves stay as internal pending data: columns,
 *    enums, model casts, and the admin-only recording validation are
 *    intact, so values can be recorded/reviewed without being
 *    published. Nothing is deleted.
 *  - Worlds behaviour is unchanged.
 *
 * Defined-not-run locally (no PHP in the authoring environment);
 * run on Jody/CI MySQL before any gate claim. Every finder value
 * below is a TEST FIXTURE recorded explicitly on fixture products —
 * never a client product attribute and never a confirmed
 * classification.
 */
class FinderNoFamilyFilterTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function makeFinderProduct(array $overrides = [], array $variantOverrides = []): Product
    {
        $product = $this->makeProduct($overrides);
        $this->makeVariant($product, $variantOverrides);

        return $product;
    }

    /** @return list<string> sorted slugs of a search response */
    private function searchSlugs(string $query): array
    {
        $response = $this->getJson('/api/v1/search'.$query)->assertOk();
        $slugs = collect($response->json('data'))->pluck('slug')->all();
        sort($slugs);

        return $slugs;
    }

    /** @return list<string> slugs in exact response order (never sorted) */
    private function orderedSearchSlugs(string $query): array
    {
        $response = $this->getJson('/api/v1/search'.$query)->assertOk();

        return collect($response->json('data'))->pluck('slug')->all();
    }

    public function test_fragrance_family_parameter_has_no_effect_on_results(): void
    {
        $recorded = $this->makeFinderProduct(['fragrance_family' => 'white_floral']);
        $other = $this->makeFinderProduct(['fragrance_family' => 'smoke_resin']);
        $unrecorded = $this->makeFinderProduct();
        // A draft carrying the requested value must not be shown either:
        // the parameter neither hides active products nor reveals
        // inactive ones.
        $this->makeFinderProduct(['fragrance_family' => 'white_floral', 'status' => 'draft']);

        $expected = [$other->slug, $recorded->slug, $unrecorded->slug];
        sort($expected);

        $this->assertSame($expected, $this->searchSlugs(''));
        foreach ([
            '?fragrance_family=white_floral',   // matches one fixture
            '?fragrance_family=smoke_resin',    // matches another
            '?fragrance_family=musk',           // matches none
            '?family=white_floral',             // retired alias
            '?family=musk&fragrance_family=white_floral', // conflicting pair
            '?fragrance_family=spicy',          // unknown value: ignored, not 422
            '?family=spicy',
            '?fragrance_family=',               // empty value
        ] as $query) {
            $this->assertSame($expected, $this->searchSlugs($query), "Query {$query} changed the result set");
        }
    }

    public function test_intensity_parameter_has_no_effect_on_results(): void
    {
        $recorded = $this->makeFinderProduct(['intensity' => 'light']);
        $other = $this->makeFinderProduct(['intensity' => 'strong']);
        $unrecorded = $this->makeFinderProduct();
        $this->makeFinderProduct(['intensity' => 'light', 'status' => 'draft']);

        $expected = [$other->slug, $recorded->slug, $unrecorded->slug];
        sort($expected);

        $this->assertSame($expected, $this->searchSlugs(''));
        foreach ([
            '?intensity=light',     // matches one fixture
            '?intensity=strong',    // matches another
            '?intensity=medium',    // matches none
            '?intensity=extreme',   // unknown value: ignored, not 422
            '?intensity=',          // empty value
        ] as $query) {
            $this->assertSame($expected, $this->searchSlugs($query), "Query {$query} changed the result set");
        }
    }

    public function test_occasion_parameters_have_no_effect_on_results(): void
    {
        $recorded = $this->makeFinderProduct(['occasion_tags' => ['evening', 'occasion']]);
        $other = $this->makeFinderProduct(['occasion_tags' => ['daytime', 'daily']]);
        $unrecorded = $this->makeFinderProduct();
        $this->makeFinderProduct(['occasion_tags' => ['evening'], 'status' => 'draft']);

        $expected = [$other->slug, $recorded->slug, $unrecorded->slug];
        sort($expected);

        $this->assertSame($expected, $this->searchSlugs(''));
        foreach ([
            '?occasion=evening',                          // old param name, matches one
            '?occasion=daily',                            // matches another
            '?occasion[]=evening&occasion[]=occasion',   // array form
            '?occasion[]=evening&occasion[]=evening',     // duplicates
            '?occasion_tags=evening',                     // field name as param
            '?occasion_tags[]=evening',
            '?occasion=wedding',                          // unknown: ignored, not 422
            '?occasion[]=evening&occasion[]=wedding',
            '?occasion=evening,daily',                    // comma-joined: ignored, not 422
            '?occasion=',                                 // empty value
            '?occasion_tags=',
        ] as $query) {
            $this->assertSame($expected, $this->searchSlugs($query), "Query {$query} changed the result set");
        }
    }

    public function test_finder_facets_and_options_omit_all_three_retired_fields(): void
    {
        $this->makeFinderProduct([
            'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong',
            'occasion_tags' => ['evening'],
        ]);

        // The public search contract offers no finder option at all:
        // no validation rule for any retired field or old param name.
        $rules = (new SearchProductsRequest)->rules();
        foreach (['fragrance_family', 'family', 'intensity', 'occasion', 'occasion_tags', 'occasion.*'] as $key) {
            $this->assertArrayNotHasKey($key, $rules);
        }

        // And the response carries no facet/option block a frontend
        // could render as finder navigation, and no match claim.
        $response = $this->getJson('/api/v1/search?fragrance_family=smoke_resin&intensity=strong&occasion=evening')
            ->assertOk();
        $topLevel = array_keys($response->json());
        sort($topLevel);
        $this->assertSame(['data', 'locale', 'meta'], $topLevel);
        foreach (['facets', 'filters', 'options', 'fragrance_family', 'family', 'intensity', 'occasion', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $response->json());
        }

        $item = $response->json('data.0');
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $item);
        }
        // No confirmed basis remains: match is honestly empty, with no
        // matched_* keys at all.
        $this->assertSame(['reasons'], array_keys($item['match']));
        $this->assertSame([], $item['match']['reasons']);
    }

    public function test_public_payloads_do_not_present_retired_fields_as_facts(): void
    {
        $product = $this->makeFinderProduct([
            'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong',
            'occasion_tags' => ['evening'],
        ]);

        // Detail (includes seo/json_ld), list, and search: every key is
        // absent (not null) and the recorded values appear nowhere in
        // the raw payload. (No retired params sent, so ignored_params
        // is [] and does not name them either.)
        $detail = $this->getJson("/api/v1/products/{$product->slug}")->assertOk();
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $detail->json('data'));
            $this->assertStringNotContainsString($key, $detail->getContent());
        }
        foreach (['smoke_resin', 'strong', 'evening'] as $value) {
            $this->assertStringNotContainsString($value, $detail->getContent());
        }

        $list = $this->getJson('/api/v1/products')->assertOk();
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $list->json('data.0'));
        }
        foreach (['smoke_resin', 'strong', 'evening'] as $value) {
            $this->assertStringNotContainsString($value, $list->getContent());
        }

        $search = $this->getJson('/api/v1/search')->assertOk();
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $search->json('data.0'));
        }
        foreach (['smoke_resin', 'strong', 'evening'] as $value) {
            $this->assertStringNotContainsString($value, $search->getContent());
        }
        $this->assertSame([], $search->json('meta.ignored_params'));
    }

    public function test_world_payload_products_carry_no_retired_field_claims(): void
    {
        // Worlds behaviour from the previous slice stays intact, and
        // the products embedded in a world payload (shared
        // ProductResource) make no retired-field claim either.
        $product = $this->makeFinderProduct([
            'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong',
            'occasion_tags' => ['evening'],
        ]);
        $world = World::query()->create([
            'slug' => 'fixture-world-'.Str::random(6),
            'title_ar' => 'عالم تجريبي',
            'title_en' => 'Fixture World',
            'description_ar' => 'وصف تحريري تجريبي',
            'description_en' => 'Fixture editorial description',
            'hero_image_url' => 'https://example.test/fixture-hero.jpg',
            'hero_image_source' => 'Fixture source (test only)',
            'hero_image_licence' => 'Fixture licence (test only)',
            // Hero alt text in both languages is part of the publish
            // gate (World::REASON_HERO_ALT_MISSING); fixture must
            // supply it like WorldsTest::makeWorld does.
            'hero_image_alt_ar' => 'نص بديل تجريبي',
            'hero_image_alt_en' => 'Fixture hero alt text',
            'status' => 'draft',
        ]);
        $world->products()->attach($product->id, ['sort_order' => 0]);
        $world->publish();

        $this->getJson('/api/v1/worlds')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $world->slug);

        $show = $this->getJson("/api/v1/worlds/{$world->slug}")
            ->assertOk()
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.slug', $product->slug);
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $show->json('data.products.0'));
        }
        foreach (['smoke_resin', 'strong', 'evening'] as $value) {
            $this->assertStringNotContainsString($value, $show->getContent());
        }
    }

    public function test_all_three_retired_params_together_neither_hide_nor_show(): void
    {
        // Reverses the old "intensity/occasion still filter" pin: with
        // all three retired params present (values "matching" one
        // fixture exactly), every active product stays visible and
        // match claims nothing.
        $match = $this->makeFinderProduct([
            'fragrance_family' => 'citrus_mineral',
            'intensity' => 'medium',
            'occasion_tags' => ['evening'],
        ]);
        $other = $this->makeFinderProduct([
            'fragrance_family' => 'woody_leather',
            'intensity' => 'strong',
            'occasion_tags' => ['daily'],
        ]);
        $unrecorded = $this->makeFinderProduct();

        $expected = [$match->slug, $other->slug, $unrecorded->slug];
        sort($expected);

        $query = '?fragrance_family=citrus_mineral&intensity=medium&occasion=evening';
        $this->assertSame($expected, $this->searchSlugs($query));
        $this->assertSame($expected, $this->searchSlugs(
            '?family=woody_leather&intensity=strong&occasion_tags[]=daily'
        ));

        $response = $this->getJson('/api/v1/search'.$query)->assertOk();
        foreach ($response->json('data') as $item) {
            $this->assertSame(['reasons' => []], $item['match']);
        }
        $this->assertSame(
            ['fragrance_family', 'intensity', 'occasion'],
            $response->json('meta.ignored_params')
        );
    }

    public function test_ignored_params_reports_fragrance_family_when_sent(): void
    {
        $this->makeFinderProduct();

        $this->getJson('/api/v1/search?fragrance_family=musk')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.ignored_params', ['fragrance_family']);
        // Empty value still counts as sent; nothing sent = empty list.
        $this->getJson('/api/v1/search?fragrance_family=')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['fragrance_family']);
        $this->getJson('/api/v1/search')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', []);
    }

    public function test_ignored_params_reports_family_alias_when_sent(): void
    {
        $this->makeFinderProduct();

        $this->getJson('/api/v1/search?family=musk')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.ignored_params', ['family']);
        // Only the params actually present are named, canonical order.
        $this->getJson('/api/v1/search?family=musk&fragrance_family=gourmand')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['fragrance_family', 'family']);
    }

    public function test_ignored_params_reports_intensity_when_sent(): void
    {
        $this->makeFinderProduct();

        $this->getJson('/api/v1/search?intensity=strong')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.ignored_params', ['intensity']);
        $this->getJson('/api/v1/search?intensity=')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['intensity']);
        // A surviving filter alongside does not add names.
        $this->getJson('/api/v1/search?intensity=strong&availability=all')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['intensity']);
    }

    public function test_ignored_params_reports_occasion_when_sent(): void
    {
        $this->makeFinderProduct();

        $this->getJson('/api/v1/search?occasion=evening')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.ignored_params', ['occasion']);
        $this->getJson('/api/v1/search?occasion[]=evening&occasion[]=daily')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['occasion']);
    }

    public function test_ignored_params_reports_occasion_tags_when_sent(): void
    {
        $this->makeFinderProduct();

        $this->getJson('/api/v1/search?occasion_tags=evening')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.ignored_params', ['occasion_tags']);
        $this->getJson('/api/v1/search?occasion_tags[]=evening')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['occasion_tags']);
    }

    public function test_same_search_query_twice_returns_exactly_the_same_order(): void
    {
        // Ties everywhere the primary key can tie: three products
        // share sort_order 0 (and the fixture variant price), one is
        // curated later. Retired-field fixture values differ across
        // them and must play no part in ordering (Brand seq 926).
        $late = $this->makeFinderProduct([
            'sort_order' => 10, 'fragrance_family' => 'musk',
            'intensity' => 'light', 'occasion_tags' => ['daytime'],
        ]);
        $first = $this->makeFinderProduct([
            'sort_order' => 0, 'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong', 'occasion_tags' => ['evening'],
        ]);
        $second = $this->makeFinderProduct([
            'sort_order' => 0, 'fragrance_family' => 'citrus_mineral',
            'intensity' => 'medium', 'occasion_tags' => ['daily'],
        ]);
        $third = $this->makeFinderProduct(['sort_order' => 0]);

        // relevance = ORDER BY sort_order ASC, id ASC: the tied three
        // fall back to id (creation) order, then the curated-late one.
        $expectedRelevance = [$first->slug, $second->slug, $third->slug, $late->slug];
        $this->assertSame($expectedRelevance, $this->orderedSearchSlugs('?sort=relevance'));
        $this->assertSame($expectedRelevance, $this->orderedSearchSlugs('?sort=relevance'));
        // Default (no sort param) is the same ordering, twice.
        $this->assertSame($expectedRelevance, $this->orderedSearchSlugs(''));
        $this->assertSame($expectedRelevance, $this->orderedSearchSlugs(''));
        // Retired parameters cannot reorder either.
        $this->assertSame(
            $expectedRelevance,
            $this->orderedSearchSlugs('?fragrance_family=musk&intensity=light&occasion=daytime')
        );

        // Every other sort mode: same query twice, exactly same order.
        // (price modes tie on the fixture price and fall back to id
        // ASC; newest falls back to id ASC under created_at ties.)
        foreach (['price_asc', 'price_desc', 'newest'] as $sort) {
            $once = $this->orderedSearchSlugs("?sort={$sort}");
            $twice = $this->orderedSearchSlugs("?sort={$sort}");
            $this->assertSame($once, $twice, "Sort {$sort} was not deterministic");
            $this->assertCount(4, $once);
        }
        // All fixture prices tie, so both price modes are pure id ASC.
        $byId = [$late->slug, $first->slug, $second->slug, $third->slug];
        $this->assertSame($byId, $this->orderedSearchSlugs('?sort=price_asc'));
        $this->assertSame($byId, $this->orderedSearchSlugs('?sort=price_desc'));
    }

    public function test_two_consecutive_search_pages_have_no_duplicates_and_no_drops(): void
    {
        // Four products, all tied on sort_order and fixture price, so
        // only the final id tiebreaker separates them across pages.
        $products = [
            $this->makeFinderProduct(['intensity' => 'strong']),
            $this->makeFinderProduct(['fragrance_family' => 'musk']),
            $this->makeFinderProduct(['occasion_tags' => ['evening']]),
            $this->makeFinderProduct(),
        ];
        $allSlugs = collect($products)->pluck('slug')->all();

        foreach (['relevance', 'price_asc', 'price_desc', 'newest'] as $sort) {
            $pageOne = $this->orderedSearchSlugs("?sort={$sort}&per_page=2&page=1");
            $pageTwo = $this->orderedSearchSlugs("?sort={$sort}&per_page=2&page=2");

            $this->assertCount(2, $pageOne, "Sort {$sort} page 1 size");
            $this->assertCount(2, $pageTwo, "Sort {$sort} page 2 size");
            // No duplicates across the page boundary...
            $this->assertSame(
                [],
                array_values(array_intersect($pageOne, $pageTwo)),
                "Sort {$sort} duplicated a product across pages"
            );
            // ...and no drops: the two pages together are every
            // product exactly once, in the same order as one big page.
            $combined = array_merge($pageOne, $pageTwo);
            $this->assertSame(
                $this->orderedSearchSlugs("?sort={$sort}&per_page=50&page=1"),
                $combined,
                "Sort {$sort} pages do not reconstruct the full order"
            );
            $sortedCombined = $combined;
            sort($sortedCombined);
            $sortedAll = $allSlugs;
            sort($sortedAll);
            $this->assertSame($sortedAll, $sortedCombined, "Sort {$sort} dropped a product");
        }
    }

    public function test_unknown_param_is_not_reported_in_ignored_params(): void
    {
        $this->makeFinderProduct();

        // Reverse of the retired-name tests: ignored_params lists the
        // known retired names only, never arbitrary unknown params.
        $this->getJson('/api/v1/search?foo=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.ignored_params', []);
        $this->getJson('/api/v1/search?foo=')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', []);
        // Alongside a retired name, only the retired name is reported.
        $response = $this->getJson('/api/v1/search?foo=1&intensity=strong')
            ->assertOk()
            ->assertJsonPath('meta.ignored_params', ['intensity']);
        $this->assertNotContains('foo', $response->json('meta.ignored_params'));
    }

    public function test_internal_pending_data_is_kept_not_deleted(): void
    {
        $product = $this->makeFinderProduct([
            'fragrance_family' => 'white_floral',
            'intensity' => 'medium',
            'occasion_tags' => ['evening'],
        ]);

        // Columns + enum casts + recorded values survive untouched.
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'fragrance_family' => 'white_floral',
            'intensity' => 'medium',
        ]);
        $fresh = $product->fresh();
        $this->assertSame(FragranceFamily::WhiteFloral, $fresh->fragrance_family);
        $this->assertSame(Intensity::Medium, $fresh->intensity);
        $this->assertSame(['evening'], $fresh->occasion_tags);
        $this->assertSame(
            ['smoke_resin', 'white_floral', 'woody_leather', 'citrus_mineral', 'musk', 'gourmand'],
            FragranceFamily::values()
        );
        $this->assertSame(['light', 'medium', 'strong'], Intensity::values());
        $this->assertSame(['daytime', 'evening', 'occasion', 'daily'], Occasion::values());

        // Admin-only recording validation still accepts/clears the
        // pending values internally (and still rejects unknown
        // values); only the public contract retired them.
        $adminRules = (new ProductFinderFieldsRequest)->rules();
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayHasKey($key, $adminRules);
        }
        $this->assertTrue(Validator::make([
            'fragrance_family' => 'musk',
            'intensity' => 'light',
            'occasion_tags' => ['daily'],
        ], $adminRules)->passes());
        $this->assertTrue(Validator::make([
            'fragrance_family' => null,
            'intensity' => null,
            'occasion_tags' => null,
        ], $adminRules)->passes());
        $this->assertTrue(Validator::make(['fragrance_family' => 'spicy'], $adminRules)->fails());
        $this->assertTrue(Validator::make(['intensity' => 'extreme'], $adminRules)->fails());
        $this->assertTrue(Validator::make(['occasion_tags' => ['wedding']], $adminRules)->fails());

        // No query scope exists to filter on any of them: re-adding
        // one is a new product decision once values are confirmed,
        // not a wiring fix.
        $this->assertFalse(method_exists(Product::class, 'scopeFragranceFamily'));
        $this->assertFalse(method_exists(Product::class, 'scopeIntensity'));
        $this->assertFalse(method_exists(Product::class, 'scopeWithOccasionTags'));

        // Public reads do not mutate or clear the pending values.
        $this->getJson("/api/v1/products/{$product->slug}")->assertOk();
        $this->getJson('/api/v1/search?fragrance_family=musk&intensity=strong&occasion=daily')->assertOk();
        $fresh = $product->fresh();
        $this->assertSame(FragranceFamily::WhiteFloral, $fresh->fragrance_family);
        $this->assertSame(Intensity::Medium, $fresh->intensity);
        $this->assertSame(['evening'], $fresh->occasion_tags);
    }
}
