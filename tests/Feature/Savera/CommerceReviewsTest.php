<?php

namespace Tests\Feature\Savera;

use App\Models\ProductReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Commerce slice — product reviews with moderation. Public reads are
 * approved-only; verified_purchase is evidence-based; no fake reviews.
 *
 * Defined-not-run locally (no PHP in the authoring environment). All
 * names/emails/orders below are TEST FIXTURES.
 */
class CommerceReviewsTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    private function submitReview(string $slug, array $overrides = [], array $headers = [])
    {
        $request = $this;
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request->postJson("/api/v1/products/{$slug}/reviews", array_merge([
            'author_name' => 'عميلة تجريبية',
            'author_email' => 'reviewer@example.test',
            'rating' => 5,
            'body' => 'ريحة ثابتة وجميلة، تجربة ممتازة.',
        ], $overrides));
    }

    public function test_submission_lands_in_moderation_and_is_not_public(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);

        $this->submitReview($product->slug)
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.verified_purchase', false);

        $data = $this->getJson("/api/v1/products/{$product->slug}/reviews")
            ->assertOk()->json();
        $this->assertSame([], $data['data'], 'pending reviews are never public');
        $this->assertSame(0, $data['summary']['count']);
        $this->assertNull($data['summary']['average_rating'], 'null, not a fake 0 rating');
    }

    public function test_approved_reviews_public_with_summary_and_locale_fields(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $admin = $this->makeUser('admin');

        $first = $this->submitReview($product->slug)->assertCreated()->json('data.id');
        $second = $this->submitReview($product->slug, [
            'author_email' => 'second@example.test', 'rating' => 3,
            'locale' => 'en', 'body' => 'Nice but light.',
        ])->assertCreated()->json('data.id');

        foreach ([$first, $second] as $id) {
            $this->actingAs($admin)
                ->postJson("/api/v1/admin/reviews/{$id}/moderate", ['status' => 'approved'])
                ->assertOk()->assertJsonPath('data.status', 'approved');
        }

        $data = $this->getJson("/api/v1/products/{$product->slug}/reviews?locale=en")
            ->assertOk()->json();
        $this->assertCount(2, $data['data']);
        $this->assertSame(2, $data['summary']['count']);
        $this->assertSame('4.00', $data['summary']['average_rating']);
        $this->assertSame(1, $data['summary']['rating_counts'][5]);
        $this->assertSame(1, $data['summary']['rating_counts'][3]);
        // Locale copy lands in its own column; the other stays null.
        $english = collect($data['data'])->firstWhere('locale', 'en');
        $this->assertSame('Nice but light.', $english['body_en']);
        $this->assertNull($english['body_ar']);
        $this->assertSame('Nice but light.', $english['body']);
        // Moderation contact never leaks publicly.
        $this->assertArrayNotHasKey('author_email', $english);
    }

    public function test_rejected_review_stays_hidden_and_resubmission_allowed(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $admin = $this->makeUser('admin');

        $id = $this->submitReview($product->slug)->assertCreated()->json('data.id');
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/reviews/{$id}/moderate",
                ['status' => 'rejected', 'note' => 'سبب داخلي'])
            ->assertOk();

        $this->getJson("/api/v1/products/{$product->slug}/reviews")
            ->assertOk()->assertJsonPath('summary.count', 0);

        // Same identity may resubmit after a rejection.
        $this->submitReview($product->slug, ['body' => 'تقييم مصحح بعد الرفض.'])
            ->assertCreated();
    }

    public function test_duplicate_live_review_refused(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);

        $this->submitReview($product->slug)->assertCreated();
        $this->submitReview($product->slug)
            ->assertStatus(422)->assertJsonPath('error.code', 'REVIEW_ALREADY_EXISTS');
        $this->assertDatabaseCount('product_reviews', 1);
    }

    public function test_validation_rating_body_and_guest_email(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);

        $this->submitReview($product->slug, ['rating' => 6])->assertStatus(422);
        $this->submitReview($product->slug, ['rating' => 0])->assertStatus(422);
        $this->submitReview($product->slug, ['body' => ''])->assertStatus(422);
        $this->submitReview($product->slug, ['author_email' => null])->assertStatus(422);
        $this->submitReview($product->slug, ['locale' => 'fr'])->assertStatus(422);
        $this->assertDatabaseCount('product_reviews', 0);
    }

    public function test_hidden_product_reviews_are_404(): void
    {
        $draft = $this->makeProduct(['status' => 'draft']);
        $this->makeVariant($draft);

        $this->getJson("/api/v1/products/{$draft->slug}/reviews")->assertStatus(404);
        $this->submitReview($draft->slug)->assertStatus(404);
        $this->getJson('/api/v1/products/no-such-product/reviews')->assertStatus(404);
    }

    public function test_verified_purchase_requires_real_order_evidence(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);
        $order = $this->makeOrder(['status' => 'delivered'], $variant);

        // Correct order + phone: verified.
        $this->submitReview($product->slug,
            ['order_public_id' => $order->public_id],
            ['X-Order-Phone' => '01550000000'])
            ->assertCreated()->assertJsonPath('data.verified_purchase', true);
        $this->assertDatabaseHas('product_reviews', [
            'verified_purchase' => true, 'order_id' => $order->id,
        ]);
    }

    public function test_failed_evidence_downgrades_to_unverified(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);
        $otherVariant = $this->makeVariant($this->makeProduct());
        $pendingOrder = $this->makeOrder(['status' => 'pending_confirmation'], $variant);
        $wrongProductOrder = $this->makeOrder(['status' => 'delivered'], $otherVariant);

        // Wrong phone.
        $this->submitReview($product->slug,
            ['order_public_id' => $pendingOrder->public_id, 'author_email' => 'a@example.test'],
            ['X-Order-Phone' => '01000000000'])
            ->assertCreated()->assertJsonPath('data.verified_purchase', false);

        // Right phone but order never passed confirmation.
        $this->submitReview($product->slug,
            ['order_public_id' => $pendingOrder->public_id, 'author_email' => 'b@example.test'],
            ['X-Order-Phone' => '01550000000'])
            ->assertCreated()->assertJsonPath('data.verified_purchase', false);

        // Delivered order that does not contain this product.
        $this->submitReview($product->slug,
            ['order_public_id' => $wrongProductOrder->public_id, 'author_email' => 'c@example.test'],
            ['X-Order-Phone' => '01550000000'])
            ->assertCreated()->assertJsonPath('data.verified_purchase', false);

        $this->assertSame(0, ProductReview::query()->where('verified_purchase', true)->count());
        $this->assertSame(0, ProductReview::query()->whereNotNull('order_id')->count(),
            'failed evidence stores no order link');
    }

    public function test_client_cannot_assert_verified_or_status(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);

        $this->submitReview($product->slug, [
            'verified_purchase' => true, 'status' => 'approved',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.verified_purchase', false);
    }

    public function test_moderation_is_admin_only(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $id = $this->submitReview($product->slug)->assertCreated()->json('data.id');
        $url = "/api/v1/admin/reviews/{$id}/moderate";

        $this->postJson($url, ['status' => 'approved'])->assertStatus(401);
        $this->actingAs($this->makeUser('customer'))
            ->postJson($url, ['status' => 'approved'])->assertStatus(403);
        $this->actingAs($this->makeUser('staff'))
            ->postJson($url, ['status' => 'approved'])->assertStatus(403);

        $this->assertSame('pending', ProductReview::query()->find($id)->status);

        // Invalid status vocabulary is a validation error, not a guess.
        $this->actingAs($this->makeUser('admin'))
            ->postJson($url, ['status' => 'live'])->assertStatus(422);
    }

    public function test_moderation_writes_audit_and_is_idempotent(): void
    {
        $product = $this->makeProduct();
        $this->makeVariant($product);
        $admin = $this->makeUser('admin');
        $id = $this->submitReview($product->slug)->assertCreated()->json('data.id');

        $this->actingAs($admin)->postJson("/api/v1/admin/reviews/{$id}/moderate",
            ['status' => 'approved'])->assertOk();
        $this->actingAs($admin)->postJson("/api/v1/admin/reviews/{$id}/moderate",
            ['status' => 'approved'])->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertDatabaseHas('audit_logs', ['action' => 'review.moderated']);
        $this->assertDatabaseHas('product_reviews', [
            'id' => $id, 'status' => 'approved', 'moderated_by' => $admin->id,
        ]);
    }
}
