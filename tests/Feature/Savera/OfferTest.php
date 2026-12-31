<?php

namespace Tests\Feature\Savera;

use App\Exceptions\SaveraApiException;
use App\Models\Offer;
use App\Services\Money;
use App\Services\OfferEngine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** AC-OFFER-01..05. P and B come from fixtures, never from client values. */
class OfferTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    public function test_AC_OFFER_01_bundle_and_half_price_math(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $this->bundleOffer($variant);
        $this->halfPriceOffer($variant);

        // quantity => expected net after offers, in terms of fixture P and B
        $cases = [
            2 => Money::mul($this->P, '1.5'),                    // 1.5P
            3 => Money::mul($this->P, '2.5'),                    // 2.5P
            4 => $this->B,                                       // B (saving 4P-B)
            6 => Money::add($this->B, Money::mul($this->P, '1.5')), // B + 1.5P
            8 => Money::mul($this->B, 2),                        // 2B
        ];

        foreach ($cases as $quantity => $expectedNet) {
            [$cartId, $token] = $this->guestCartWith([$variant->id => $quantity]);
            $quote = $this->withHeader('X-Cart-Token', $token)
                ->postJson("/api/v1/carts/{$cartId}/quote")->assertOk()->json('data');
            $this->assertSame(
                $expectedNet,
                $quote['net_after_discounts'],
                "quantity {$quantity} should net {$expectedNet}"
            );
        }
    }

    public function test_AC_OFFER_01_bundle_not_forced_when_dearer_than_half_price(): void
    {
        // Spec §5.1 clarification (2026-12-31): with B > 3P the bundle is
        // not mandatory — the engine must pick the cheapest combination
        // (second-half-price twice = 3P), never force the bundle.
        $variant = $this->makeVariant($this->makeProduct());
        $this->bundleOffer($variant, bundlePrice: Money::mul($this->P, '3.5')); // B = 3.5P > 3P
        $this->halfPriceOffer($variant);

        [$cartId, $token] = $this->guestCartWith([$variant->id => 4]);
        $quote = $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote")->assertOk()->json('data');

        $this->assertSame(
            Money::mul($this->P, 3),
            $quote['net_after_discounts'],
            'B > 3P: cheapest combination (3P) wins, bundle not forced'
        );
        $this->assertNotSame(
            'باندل 4 × 50 مل',
            $quote['adjustments'][0]['label_ar'] ?? null,
            'applied offer must not be the dearer bundle'
        );
    }

    public function test_AC_OFFER_02_cheapest_deterministic_offer_wins(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $this->bundleOffer($variant, priority: 10);
        $this->halfPriceOffer($variant, priority: 20);
        // Fourth free: buy 3 get 1 => net 3P, worse than bundle B for 4 units.
        $this->makeOffer([
            'code' => 'fourth_free',
            'name_ar' => 'الرابعة مجانًا',
            'type' => 'buy_x_get_y_free',
            'config' => ['eligible_variant_ids' => [$variant->id], 'buy' => 3, 'get' => 1],
            'priority' => 30,
        ]);

        [$cartId, $token] = $this->guestCartWith([$variant->id => 4]);
        $first = $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote")->assertOk()->json('data');
        $second = $this->withHeader('X-Cart-Token', $token)
            ->postJson("/api/v1/carts/{$cartId}/quote")->assertOk()->json('data');

        $this->assertSame($this->B, $first['net_after_discounts'], 'cheapest combination wins');
        $this->assertSame($first['adjustments'], $second['adjustments'], 'same input, same output');
        $this->assertSame('باندل 4 × 50 مل', $first['adjustments'][0]['label_ar'], 'applied offer is named');

        // The applied offer is snapshotted by name on the order.
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $first['fingerprint']))
            ->assertCreated()
            ->assertJsonPath('data.adjustments.0.label_ar', 'باندل 4 × 50 مل');
    }

    public function test_AC_OFFER_03_conflicting_priority_rejected(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $this->bundleOffer($variant, priority: 10);

        $candidate = new Offer([
            'code' => 'clash',
            'name_ar' => 'عرض متعارض',
            'type' => 'second_half_price',
            'config' => ['eligible_variant_ids' => [$variant->id]],
            'priority' => 10,
            'stackable' => false,
            'status' => 'active',
        ]);

        try {
            OfferEngine::assertNoPriorityConflict($candidate, Offer::query()->where('status', 'active')->get());
            $this->fail('conflicting priority must be rejected explicitly');
        } catch (SaveraApiException $e) {
            $this->assertSame('OFFER_PRIORITY_CONFLICT', $e->errorCode);
        }

        // Boot validation fails loudly if conflicting rows reached the data.
        Offer::query()->create([
            'code' => 'smuggled', 'name_ar' => 'مهرب', 'type' => 'second_half_price',
            'config' => ['eligible_variant_ids' => [$variant->id]],
            'priority' => 10, 'stackable' => false, 'status' => 'active',
        ]);
        $this->expectException(SaveraApiException::class);
        OfferEngine::validateActiveOffers(Offer::query()->where('status', 'active')->get());
    }

    public function test_AC_OFFER_04_offer_expires_before_confirm(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        $offer = $this->halfPriceOffer($variant);
        [$cartId, $token] = $this->guestCartWith([$variant->id => 2]);
        $fingerprintWithOffer = $this->quoteFingerprint($cartId, $token);

        $offer->update(['ends_at' => now()->subMinute()]);

        // Confirming at the expired-offer total is refused with the new summary.
        $response = $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $fingerprintWithOffer))
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PRICE_CHANGED');
        $this->assertSame(
            Money::mul($this->P, 2),
            $response->json('error.details.quote.net_after_discounts'),
            'expired offer must not discount the new total'
        );

        // Explicit confirmation of the new total succeeds.
        $newFingerprint = $response->json('error.details.quote.fingerprint');
        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $this->confirmPayload($cartId, $newFingerprint))
            ->assertCreated()
            ->assertJsonPath('data.discount_total', '0.00');
    }

    public function test_AC_OFFER_05_client_price_tamper_rejected(): void
    {
        $variant = $this->makeVariant($this->makeProduct());
        [$cartId, $token] = $this->guestCartWith([$variant->id => 1]);
        $fingerprint = $this->quoteFingerprint($cartId, $token);

        $payload = $this->confirmPayload($cartId, $fingerprint);
        $payload['total'] = '1.00'; // tampered client-side total

        $this->withHeader('X-Cart-Token', $token)
            ->postJson('/api/v1/checkout/confirm', $payload)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'PRICE_MISMATCH');
        $this->assertDatabaseCount('orders', 0);
    }
}
