<?php

namespace Tests\Feature\Savera;

use App\Enums\FragranceFamily;
use App\Enums\Intensity;
use App\Enums\Occasion;
use App\Http\Requests\Api\V1\ProductFinderFieldsRequest;
use App\Models\Product;
use App\Models\ProductTranslation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Finder fields slice (Scent Worlds + Finder v1, section 6): notes
 * exposure + internal pending finder data. ALL THREE finder fields
 * are retired from public filtering/exposure for v1 (fragrance_family
 * Brand seq 906; intensity and occasion_tags by the same rule, Brand
 * seq 916): internal pending data only — the dedicated
 * FinderNoFamilyFilterTest pins that contract; the cases below were
 * updated so nothing here expects any of them to filter or be exposed.
 *
 * Defined-not-run locally (no PHP in the authoring environment);
 * run on Jody/CI MySQL before any gate claim. Every attribute value
 * below is a TEST FIXTURE recorded explicitly on fixture products —
 * never a client product attribute and never derived from a name or
 * from notes text.
 */
class FinderFieldsTest extends TestCase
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

    public function test_enum_vocabularies_are_exactly_the_documented_values(): void
    {
        $this->assertSame(
            ['smoke_resin', 'white_floral', 'woody_leather', 'citrus_mineral', 'musk', 'gourmand'],
            FragranceFamily::values()
        );
        $this->assertSame(['light', 'medium', 'strong'], Intensity::values());
        $this->assertSame(['daytime', 'evening', 'occasion', 'daily'], Occasion::values());
        foreach (FragranceFamily::cases() as $case) {
            $this->assertNotSame('', $case->labelAr());
            $this->assertNotSame('', $case->labelEn());
        }
    }


    public function test_product_detail_exposes_notes_but_no_retired_finder_fields(): void
    {
        $product = $this->makeFinderProduct([
            'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong',
            'occasion_tags' => ['evening', 'occasion'],
        ]);
        ProductTranslation::query()->create([
            'product_id' => $product->id, 'locale' => 'ar',
            'name' => 'عطر تجريبي', 'notes' => 'نوتات تجريبية',
        ]);

        $response = $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.notes', 'نوتات تجريبية');
        // No match claim outside search, and no concentration field
        // while the client decision on displaying it is still pending.
        $this->assertArrayNotHasKey('match', $response->json('data'));
        $this->assertArrayNotHasKey('concentration', $response->json('data'));
        // All three retired for v1: absent entirely (not even null),
        // even though values are recorded internally on this fixture.
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $response->json('data'));
        }
    }


    public function test_unrecorded_notes_are_honest_null_and_retired_fields_absent(): void
    {
        $product = $this->makeFinderProduct();

        $response = $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()
            ->assertJsonPath('data.notes', null);
        // Retired for v1: absent entirely, not honest-null slots.
        foreach (['fragrance_family', 'intensity', 'occasion_tags'] as $key) {
            $this->assertArrayNotHasKey($key, $response->json('data'));
        }
    }


    public function test_empty_occasion_list_stays_internal_and_unexposed(): void
    {
        // [] (recorded as no tags) vs null (not recorded) remains an
        // internal distinction; neither is exposed publicly in v1.
        $product = $this->makeFinderProduct(['occasion_tags' => []]);

        $response = $this->getJson("/api/v1/products/{$product->slug}")->assertOk();
        $this->assertArrayNotHasKey('occasion_tags', $response->json('data'));
        $this->assertSame([], $product->fresh()->occasion_tags);
    }

    public function test_notes_are_locale_aware_with_documented_fallback(): void
    {
        $product = $this->makeFinderProduct();
        ProductTranslation::query()->create([
            'product_id' => $product->id, 'locale' => 'ar',
            'name' => 'عطر تجريبي', 'notes' => 'نوتات عربية تجريبية',
        ]);

        // English notes not recorded yet: fall back to the Arabic notes
        // rather than blanking the field (Product::localized() chain).
        $this->getJson("/api/v1/products/{$product->slug}?locale=en")
            ->assertOk()
            ->assertJsonPath('data.notes', 'نوتات عربية تجريبية');

        ProductTranslation::query()->create([
            'product_id' => $product->id, 'locale' => 'en',
            'name' => 'Fixture Perfume', 'notes' => 'Fixture English notes',
        ]);
        $this->getJson("/api/v1/products/{$product->slug}?locale=en")
            ->assertOk()
            ->assertJsonPath('data.notes', 'Fixture English notes');
        $this->getJson("/api/v1/products/{$product->slug}?locale=ar")
            ->assertOk()
            ->assertJsonPath('data.notes', 'نوتات عربية تجريبية');
    }

    public function test_search_ignores_retired_fragrance_family_parameter(): void
    {
        // Retired for v1 (Brand seq 906): the parameter must not
        // filter, hide, or show anything — both products stay visible
        // whichever value a stale client sends.
        $this->makeFinderProduct(['fragrance_family' => 'white_floral']);
        $this->makeFinderProduct(['fragrance_family' => 'smoke_resin']);

        $this->getJson('/api/v1/search?fragrance_family=white_floral')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/search?fragrance_family=smoke_resin')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    public function test_search_ignores_family_alias_and_conflicting_alias(): void
    {
        $this->makeFinderProduct(['fragrance_family' => 'musk']);
        $this->makeFinderProduct(['fragrance_family' => 'gourmand']);

        // Old alias, and alias+canonical disagreeing: both ignored,
        // never a 422 and never a filter.
        $this->getJson('/api/v1/search?family=musk')
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/search?family=musk&fragrance_family=gourmand')
            ->assertOk()->assertJsonPath('meta.total', 2);
    }


    public function test_search_ignores_retired_intensity_parameter(): void
    {
        $this->makeFinderProduct(['intensity' => 'light']);
        $this->makeFinderProduct(['intensity' => 'strong']);

        // Retired for v1 (Brand seq 916): ignored, visibly reported,
        // never a filter and never a 422.
        $this->getJson('/api/v1/search?intensity=light')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.ignored_params', ['intensity']);
    }


    public function test_search_ignores_retired_occasion_parameter(): void
    {
        $this->makeFinderProduct(['occasion_tags' => ['daytime', 'daily']]);
        $this->makeFinderProduct(['occasion_tags' => ['evening']]);

        $this->getJson('/api/v1/search?occasion=daily')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.ignored_params', ['occasion']);
    }


    public function test_search_ignores_multiple_occasion_values(): void
    {
        $this->makeFinderProduct(['occasion_tags' => ['evening', 'occasion']]);
        $this->makeFinderProduct(['occasion_tags' => ['evening']]);

        $this->getJson('/api/v1/search?occasion[]=evening&occasion[]=occasion')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.ignored_params', ['occasion']);
        $this->getJson('/api/v1/search?occasion[]=evening&occasion[]=evening')
            ->assertOk()->assertJsonPath('meta.total', 2);
    }


    public function test_search_combined_retired_params_do_not_narrow_results(): void
    {
        $full = $this->makeFinderProduct([
            'fragrance_family' => 'woody_leather',
            'intensity' => 'medium',
            'occasion_tags' => ['evening'],
        ]);
        $this->makeFinderProduct([
            'fragrance_family' => 'woody_leather',
            'intensity' => 'strong',
            'occasion_tags' => ['evening'],
        ]);
        $this->makeFinderProduct([
            'fragrance_family' => 'citrus_mineral',
            'intensity' => 'medium',
            'occasion_tags' => ['evening'],
        ]);

        // All three retired: combined, they narrow nothing.
        $response = $this->getJson('/api/v1/search?fragrance_family=woody_leather&intensity=medium&occasion=evening')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.ignored_params', ['fragrance_family', 'intensity', 'occasion']);
        $this->assertContains($full->slug, collect($response->json('data'))->pluck('slug')->all());
    }


    public function test_null_and_recorded_products_both_present_with_retired_params(): void
    {
        $unrecorded = $this->makeFinderProduct();
        $recorded = $this->makeFinderProduct([
            'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong',
            'occasion_tags' => ['evening'],
        ]);

        $this->getJson('/api/v1/search')
            ->assertOk()->assertJsonPath('meta.total', 2);
        // Retired parameters exclude neither the recorded nor the
        // unrecorded product.
        foreach ([
            'fragrance_family=smoke_resin',
            'intensity=strong',
            'occasion=evening',
            'occasion_tags=evening',
        ] as $filter) {
            $this->getJson("/api/v1/search?{$filter}")
                ->assertOk()
                ->assertJsonPath('meta.total', 2);
        }
        $this->assertNotSame($unrecorded->slug, $recorded->slug);
    }

    public function test_family_is_never_guessed_from_notes_text(): void
    {
        // Notes mention a resin ingredient, but no family was recorded
        // and the field is retired for v1 anyway: the parameter is
        // ignored (product stays in the ordinary result set) and no
        // family is derived or exposed as a claim.
        $product = $this->makeFinderProduct();
        ProductTranslation::query()->create([
            'product_id' => $product->id, 'locale' => 'ar',
            'name' => 'عطر تجريبي', 'notes' => 'عود ولبان تجريبي',
        ]);

        $response = $this->getJson('/api/v1/search?fragrance_family=smoke_resin')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', $product->slug);
        $this->assertArrayNotHasKey('fragrance_family', $response->json('data.0'));
        $this->assertNull($product->fresh()->fragrance_family);
    }


    public function test_invalid_retired_param_values_are_ignored_not_422(): void
    {
        // All three retired: even unknown values are ignored (and
        // named in meta.ignored_params), never a 422.
        $this->getJson('/api/v1/search?fragrance_family=spicy')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['fragrance_family']);
        $this->getJson('/api/v1/search?family=spicy')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['family']);
        $this->getJson('/api/v1/search?intensity=extreme')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['intensity']);
        $this->getJson('/api/v1/search?occasion=wedding')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['occasion']);
        $this->getJson('/api/v1/search?occasion[]=evening&occasion[]=wedding')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['occasion']);
        $this->getJson('/api/v1/search?occasion=evening,daily')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['occasion']);
        $this->getJson('/api/v1/search?occasion_tags=wedding')
            ->assertOk()->assertJsonPath('meta.ignored_params', ['occasion_tags']);
    }


    public function test_match_reasons_never_claim_retired_fields(): void
    {
        $this->makeFinderProduct([
            'fragrance_family' => 'smoke_resin',
            'intensity' => 'strong',
            'occasion_tags' => ['evening', 'occasion'],
        ]);

        // Even with all three retired params "matching" the recorded
        // fixture values, match is honestly empty: no matched_* keys.
        $response = $this->getJson('/api/v1/search?fragrance_family=smoke_resin&intensity=strong&occasion=evening')
            ->assertOk()
            ->assertJsonPath('data.0.match.reasons', []);
        $this->assertSame(['reasons'], array_keys($response->json('data.0.match')));
    }


    public function test_match_reasons_are_empty_without_retired_params(): void
    {
        $this->makeFinderProduct([
            'fragrance_family' => 'musk',
            'intensity' => 'light',
            'occasion_tags' => ['daily'],
        ]);

        $response = $this->getJson('/api/v1/search')
            ->assertOk()
            ->assertJsonPath('data.0.match.reasons', [])
            ->assertJsonPath('meta.ignored_params', []);
        $this->assertSame(['reasons'], array_keys($response->json('data.0.match')));
    }


    public function test_retired_params_keep_status_and_availability_rules(): void
    {
        $fields = ['fragrance_family' => 'gourmand', 'intensity' => 'medium'];
        $this->makeFinderProduct($fields + ['status' => 'draft']);
        $outOfStock = $this->makeFinderProduct($fields, ['stock_quantity' => 0]);

        // Draft never appears (retired params cannot show it);
        // out-of-stock appears without an availability filter and
        // disappears with availability=in_stock, exactly as before.
        $this->getJson('/api/v1/search?intensity=medium')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.slug', $outOfStock->slug);
        $this->getJson('/api/v1/search?intensity=medium&availability=in_stock')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_admin_request_authorizes_admin_only(): void
    {
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('customer');

        $asAdmin = ProductFinderFieldsRequest::create('/admin/products/1/finder-fields', 'PATCH');
        $asAdmin->setUserResolver(fn () => $admin);
        $this->assertTrue($asAdmin->authorize());

        $asCustomer = ProductFinderFieldsRequest::create('/admin/products/1/finder-fields', 'PATCH');
        $asCustomer->setUserResolver(fn () => $customer);
        $this->assertFalse($asCustomer->authorize());

        // Guest: no user at all can never write finder fields.
        $asGuest = ProductFinderFieldsRequest::create('/admin/products/1/finder-fields', 'PATCH');
        $asGuest->setUserResolver(fn () => null);
        $this->assertFalse($asGuest->authorize());
    }

    public function test_admin_request_rules_accept_set_and_clear_and_reject_unknown(): void
    {
        $rules = (new ProductFinderFieldsRequest)->rules();

        $this->assertTrue(Validator::make([
            'fragrance_family' => 'citrus_mineral',
            'intensity' => 'light',
            'occasion_tags' => ['daytime', 'daily'],
        ], $rules)->passes());

        // Clearing back to "not recorded yet" is always allowed.
        $this->assertTrue(Validator::make([
            'fragrance_family' => null,
            'intensity' => null,
            'occasion_tags' => null,
        ], $rules)->passes());
        $this->assertTrue(Validator::make([], $rules)->passes());

        foreach ([
            ['fragrance_family' => 'spicy'],
            ['intensity' => 'extreme'],
            ['occasion_tags' => ['wedding']],
            ['occasion_tags' => ['evening', 'evening']],
            ['occasion_tags' => 'evening'],
        ] as $payload) {
            $this->assertTrue(
                Validator::make($payload, $rules)->fails(),
                'Payload should fail validation: '.json_encode($payload)
            );
        }
    }

    public function test_admin_can_set_and_clear_fields_on_the_model(): void
    {
        $product = $this->makeFinderProduct();
        $rules = (new ProductFinderFieldsRequest)->rules();

        $set = Validator::make([
            'fragrance_family' => 'white_floral',
            'intensity' => 'medium',
            'occasion_tags' => ['daytime', 'occasion'],
        ], $rules)->validate();
        $product->update($set);

        $product->refresh();
        $this->assertSame(FragranceFamily::WhiteFloral, $product->fragrance_family);
        $this->assertSame(Intensity::Medium, $product->intensity);
        $this->assertSame(['daytime', 'occasion'], $product->occasion_tags);
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'fragrance_family' => 'white_floral',
            'intensity' => 'medium',
        ]);

        $clear = Validator::make([
            'fragrance_family' => null,
            'intensity' => null,
            'occasion_tags' => null,
        ], $rules)->validate();
        $product->update($clear);

        $product->refresh();
        $this->assertNull($product->fragrance_family);
        $this->assertNull($product->intensity);
        $this->assertNull($product->occasion_tags);
    }
}
