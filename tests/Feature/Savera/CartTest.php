<?php

namespace Tests\Feature\Savera;

use App\Services\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** AC-CART-02/03/05 (01 and 04 are e2e — tests/e2e/cart.spec.ts). */
class CartTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    public function test_AC_CART_02_price_change_notice(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        $oldFingerprint = $this->quoteFingerprint($cartId, $token);

        $variant->update(['price' => Money::add($this->P, '50.00')]);

        $response = $this->withHeader('X-Cart-Token', $token)
            ->getJson("/api/v1/carts/{$cartId}")->assertOk();
        $response->assertJsonPath('data.lines.0.unit_price', Money::add($this->P, '50.00'));
        $this->assertContains('PRICE_UPDATED', array_column($response->json('data.notices'), 'code'));

        // Confirming against the old quote is impossible: 409 PRICE_CHANGED.
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $oldFingerprint))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_CHANGED');
    }

    public function test_AC_CART_03_guest_cart_merges_on_login(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product, ['stock_quantity' => 3]);
        $user = $this->makeUser();

        // Account cart already holds 2; guest cart holds 2 more. Stock is 3.
        $this->actingAs($user)->postJson('/api/v1/carts')->assertOk();
        $accountCartId = $this->actingAs($user)->postJson('/api/v1/carts')->json('data.cart_id');
        $this->actingAs($user)->postJson("/api/v1/carts/{$accountCartId}/items", [
            'variant_id' => $variant->id, 'quantity' => 2,
        ])->assertOk();
        auth()->logout();

        [$guestCartId, $token] = $this->guestCartWith([$variant->id => 2]);

        $response = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'fixture-password',
                'guest_cart_id' => $guestCartId,
            ])->assertOk();

        $lines = $response->json('cart.lines');
        $this->assertCount(1, $lines, 'merged cart must not duplicate the variant');
        $this->assertSame(3, $lines[0]['quantity'], 'quantities add up, capped by stock');
    }

    public function test_AC_CART_05_disabled_product_removed_from_cart(): void
    {
        $product = $this->makeProduct();
        $variantA = $this->makeVariant($product);
        $variantB = $this->makeVariant($product, ['label_ar' => '100 مل', 'size_ml' => 100]);
        [$cartId, $token] = $this->guestCartWith([$variantA->id => 1, $variantB->id => 1]);

        $variantA->update(['status' => 'disabled']);

        $response = $this->withHeader('X-Cart-Token', $token)
            ->getJson("/api/v1/carts/{$cartId}")->assertOk();
        $this->assertCount(1, $response->json('data.lines'));
        $this->assertSame($variantB->id, $response->json('data.lines.0.variant_id'));
        $this->assertContains('PRODUCT_REMOVED_FROM_CART', array_column($response->json('data.notices'), 'code'));
        $response->assertJsonPath('data.subtotal', $this->P);

        // The rest of the order can still complete.
        $fingerprint = $this->quoteFingerprint($cartId, $token);
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprint))
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending_confirmation');
    }
}
