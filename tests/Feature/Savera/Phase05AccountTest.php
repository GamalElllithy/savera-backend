<?php

namespace Tests\Feature\Savera;

use App\Models\CustomerAddress;
use App\Models\WishlistItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** PHASE 05: addresses + wishlist (owner scope, default invariant). */
class Phase05AccountTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function addressPayload(array $overrides = []): array
    {
        return array_merge([
            'label' => 'البيت',
            'recipient_name' => 'عميل تجريبي',
            'phone' => '01550000000',
            'governorate' => 'القاهرة',
            'city' => 'مدينة نصر',
            'address_text' => 'شارع تجريبي ١',
        ], $overrides);
    }

    public function test_guest_cannot_use_account_endpoints(): void
    {
        $this->getJson('/api/v1/account/addresses')->assertStatus(401);
        $this->postJson('/api/v1/account/addresses', $this->addressPayload())->assertStatus(401);
        $this->getJson('/api/v1/account/wishlist')->assertStatus(401);
        $this->postJson('/api/v1/account/wishlist', ['product_id' => 1])->assertStatus(401);
    }

    public function test_guest_browser_style_request_gets_401_json_not_redirect_or_500(): void
    {
        // No Accept: application/json — a browser address-bar request.
        // Stock 'auth' middleware would redirect to the named 'login'
        // route, which this package does not define (500). The account
        // API must answer 401 JSON instead, with no Location header.
        foreach (['/api/v1/account/addresses', '/api/v1/account/wishlist'] as $url) {
            $response = $this->call('GET', $url, [], [], [], [
                'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
            ]);

            $response->assertStatus(401)
                ->assertHeaderMissing('Location')
                ->assertJsonPath('error.code', 'UNAUTHENTICATED');
            $this->assertStringContainsString(
                'application/json',
                (string) $response->headers->get('Content-Type')
            );
        }
    }

    public function test_guest_json_request_still_gets_401_with_same_error_shape(): void
    {
        $this->getJson('/api/v1/account/addresses')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->getJson('/api/v1/account/wishlist')
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_authenticated_owner_passes_account_middleware_browser_style(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user)->postJson('/api/v1/account/addresses', $this->addressPayload())
            ->assertCreated();

        // Same browser-style Accept header as the guest case: the
        // middleware must let the owner through, not 401/redirect.
        $this->actingAs($user)->call('GET', '/api/v1/account/addresses', [], [], [], [
            'HTTP_ACCEPT' => 'text/html,application/xhtml+xml',
        ])->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($user)->getJson('/api/v1/account/wishlist')
            ->assertOk()->assertJsonPath('data', []);
    }

    public function test_address_crud_happy_path_and_first_address_is_default(): void
    {
        $user = $this->makeUser();

        $created = $this->actingAs($user)
            ->postJson('/api/v1/account/addresses', $this->addressPayload())
            ->assertCreated()
            ->assertJsonPath('data.is_default', true)
            ->json('data');

        $this->actingAs($user)->getJson('/api/v1/account/addresses')
            ->assertOk()->assertJsonCount(1, 'data');

        $this->actingAs($user)
            ->patchJson("/api/v1/account/addresses/{$created['id']}", ['city' => 'المعادي'])
            ->assertOk()->assertJsonPath('data.city', 'المعادي')
            ->assertJsonPath('data.is_default', true);

        $this->actingAs($user)
            ->deleteJson("/api/v1/account/addresses/{$created['id']}")
            ->assertOk()->assertJsonPath('data.deleted', true);
        $this->actingAs($user)->getJson('/api/v1/account/addresses')
            ->assertOk()->assertJsonPath('data', []);
    }

    public function test_default_invariant_across_create_switch_unset_and_delete(): void
    {
        $user = $this->makeUser();
        $a = $this->actingAs($user)->postJson('/api/v1/account/addresses', $this->addressPayload())
            ->assertCreated()->json('data');
        $b = $this->actingAs($user)->postJson('/api/v1/account/addresses',
            $this->addressPayload(['label' => 'الشغل']))->assertCreated()->json('data');
        $this->assertFalse($b['is_default']);

        // Explicit default on create switches atomically.
        $c = $this->actingAs($user)->postJson('/api/v1/account/addresses',
            $this->addressPayload(['is_default' => true]))->assertCreated()->json('data');
        $this->assertSame(1, CustomerAddress::query()
            ->where('user_id', $user->id)->where('is_default', true)->count());
        $this->assertTrue(CustomerAddress::query()->find($c['id'])->is_default);

        // Make-default endpoint.
        $this->actingAs($user)->postJson("/api/v1/account/addresses/{$a['id']}/default")
            ->assertOk()->assertJsonPath('data.is_default', true);

        // Unsetting the default promotes the oldest other address.
        $this->actingAs($user)->patchJson("/api/v1/account/addresses/{$a['id']}",
            ['is_default' => false])->assertOk()->assertJsonPath('data.is_default', false);
        $this->assertSame(1, CustomerAddress::query()
            ->where('user_id', $user->id)->where('is_default', true)->count());

        // Deleting the default promotes a replacement; invariant holds.
        $default = CustomerAddress::query()->where('user_id', $user->id)
            ->where('is_default', true)->first();
        $this->actingAs($user)->deleteJson("/api/v1/account/addresses/{$default->id}")
            ->assertOk();
        $this->assertSame(1, CustomerAddress::query()
            ->where('user_id', $user->id)->where('is_default', true)->count());
    }

    public function test_address_validation_and_user_id_not_mass_assignable(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();

        $this->actingAs($user)->postJson('/api/v1/account/addresses',
            $this->addressPayload(['phone' => 'not-a-phone']))
            ->assertStatus(422)->assertJsonValidationErrors(['phone']);

        $payload = $this->addressPayload();
        unset($payload['address_text']);
        $this->actingAs($user)->postJson('/api/v1/account/addresses', $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['address_text']);

        $created = $this->actingAs($user)->postJson('/api/v1/account/addresses',
            $this->addressPayload(['user_id' => $other->id]))
            ->assertCreated()->json('data');
        $this->assertSame($user->id, CustomerAddress::query()->find($created['id'])->user_id);
    }

    public function test_other_customers_address_is_404_everywhere_and_policy_denies(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $address = $this->actingAs($owner)
            ->postJson('/api/v1/account/addresses', $this->addressPayload())
            ->assertCreated()->json('data');

        $this->actingAs($stranger)->getJson("/api/v1/account/addresses/{$address['id']}")
            ->assertStatus(404);
        $this->actingAs($stranger)->patchJson("/api/v1/account/addresses/{$address['id']}",
            ['city' => 'x'])->assertStatus(404);
        $this->actingAs($stranger)->deleteJson("/api/v1/account/addresses/{$address['id']}")
            ->assertStatus(404);
        $this->actingAs($stranger)->getJson('/api/v1/account/addresses')
            ->assertOk()->assertJsonPath('data', []);

        $model = CustomerAddress::query()->find($address['id']);
        $this->assertTrue($owner->can('update', $model));
        $this->assertFalse($stranger->can('update', $model));
        $this->assertFalse($stranger->can('delete', $model));
    }

    public function test_wishlist_add_list_remove_variant_aware_and_idempotent(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);

        $first = $this->actingAs($user)->postJson('/api/v1/account/wishlist', [
            'product_id' => $product->id, 'variant_id' => $variant->id,
        ])->assertCreated()
            ->assertJsonPath('data.is_available', true)
            ->assertJsonPath('data.variant.sku', $variant->sku)
            ->json('data');

        // Double-tap: same entry, 200, no duplicate row.
        $this->actingAs($user)->postJson('/api/v1/account/wishlist', [
            'product_id' => $product->id, 'variant_id' => $variant->id,
        ])->assertOk()->assertJsonPath('data.id', $first['id']);
        $this->assertSame(1, WishlistItem::query()->count());

        // Product-level wish is a distinct entry from the variant wish.
        $this->actingAs($user)->postJson('/api/v1/account/wishlist', [
            'product_id' => $product->id,
        ])->assertCreated()->assertJsonPath('data.variant', null);
        $this->actingAs($user)->postJson('/api/v1/account/wishlist', [
            'product_id' => $product->id,
        ])->assertOk();
        $this->assertSame(2, WishlistItem::query()->count());

        $this->actingAs($user)->getJson('/api/v1/account/wishlist?locale=en')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.product.name', 'Fixture Perfume');

        $this->actingAs($user)->deleteJson("/api/v1/account/wishlist/{$first['id']}")
            ->assertOk()->assertJsonPath('data.deleted', true);
        $this->assertSame(1, WishlistItem::query()->count());
    }

    public function test_wishlist_validation_variant_mismatch_and_inactive_product(): void
    {
        $user = $this->makeUser();
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $otherProduct = $this->makeProduct();
        $foreignVariant = $this->makeVariant($otherProduct);
        $inactive = $this->makeProduct(['status' => 'disabled']);
        $this->makeVariant($inactive);

        $this->actingAs($user)->postJson('/api/v1/account/wishlist', [])
            ->assertStatus(422)->assertJsonValidationErrors(['product_id']);
        $this->actingAs($user)->postJson('/api/v1/account/wishlist', [
            'product_id' => $product->id, 'variant_id' => $foreignVariant->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['variant_id']);
        $this->actingAs($user)->postJson('/api/v1/account/wishlist', [
            'product_id' => $inactive->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['product_id']);
        $this->assertSame(0, WishlistItem::query()->count());
    }

    public function test_wishlist_other_customer_cannot_see_or_delete_and_unavailable_stays_listed(): void
    {
        $owner = $this->makeUser();
        $stranger = $this->makeUser();
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);

        $item = $this->actingAs($owner)->postJson('/api/v1/account/wishlist', [
            'product_id' => $product->id, 'variant_id' => $variant->id,
        ])->assertCreated()->json('data');

        $this->actingAs($stranger)->getJson('/api/v1/account/wishlist')
            ->assertOk()->assertJsonPath('data', []);
        $this->actingAs($stranger)->deleteJson("/api/v1/account/wishlist/{$item['id']}")
            ->assertStatus(404);

        $model = WishlistItem::query()->find($item['id']);
        $this->assertTrue($owner->can('delete', $model));
        $this->assertFalse($stranger->can('delete', $model));

        // Product disabled later: entry remains, honestly unavailable.
        $product->update(['status' => 'disabled']);
        $this->actingAs($owner)->getJson('/api/v1/account/wishlist')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.is_available', false);
    }
}
