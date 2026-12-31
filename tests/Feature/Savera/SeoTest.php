<?php

namespace Tests\Feature\Savera;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/** AC-SEO-01..04, backend obligations (spec §8). */
class SeoTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    public function test_AC_SEO_01_unique_title_description(): void
    {
        $a = $this->makeProduct(['seo_title' => 'عنوان أ', 'seo_description' => 'وصف أ']);
        $b = $this->makeProduct(['seo_title' => 'عنوان ب', 'seo_description' => 'وصف ب']);
        $this->makeVariant($a);
        $this->makeVariant($b);

        $seoA = $this->getJson("/api/v1/products/{$a->slug}")->assertOk()->json('seo');
        $seoB = $this->getJson("/api/v1/products/{$b->slug}")->assertOk()->json('seo');

        $this->assertNotSame($seoA['title'], $seoB['title']);
        $this->assertNotSame($seoA['description'], $seoB['description']);
        $this->assertNotEmpty($seoA['title']);
        $this->assertNotEmpty($seoA['description']);
    }

    public function test_AC_SEO_02_open_graph_absolute_1200x630(): void
    {
        $product = $this->makeProduct([
            'og_image_url' => 'https://example.test/og/fixture-1200x630.jpg',
        ]);
        $this->makeVariant($product);

        $og = $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()->json('seo.open_graph');

        $this->assertSame(1200, $og['image_width']);
        $this->assertSame(630, $og['image_height']);
        $this->assertStringStartsWith('https://', $og['image'], 'absolute URL');
        $this->assertStringStartsWith('http', $og['url'], 'absolute canonical/OG URL');
        // Live check that the image URL returns 200 belongs to the deployed
        // frontend asset, verified in e2e against the real host (not here).
    }

    public function test_AC_SEO_03_jsonld_price_matches_server(): void
    {
        $product = $this->makeProduct();
        $variant = $this->makeVariant($product);

        $jsonLd = $this->getJson("/api/v1/products/{$product->slug}")
            ->assertOk()->json('json_ld');

        $productLd = collect($jsonLd)->firstWhere('@type', 'Product');
        $breadcrumbLd = collect($jsonLd)->firstWhere('@type', 'BreadcrumbList');
        $this->assertNotNull($productLd);
        $this->assertNotNull($breadcrumbLd);
        $this->assertSame($this->P, $productLd['offers']['price'], 'price from DB at request time');

        // Changing the DB price changes JSON-LD with no hand edit anywhere.
        $variant->update(['price' => '250.00']);
        $updated = $this->getJson("/api/v1/products/{$product->slug}")->json('json_ld');
        $this->assertSame('250.00', collect($updated)->firstWhere('@type', 'Product')['offers']['price']);
    }

    public function test_AC_SEO_04_canonical_present(): void
    {
        $a = $this->makeProduct();
        $b = $this->makeProduct();
        $this->makeVariant($a);
        $this->makeVariant($b);

        $canonicalA = $this->getJson("/api/v1/products/{$a->slug}")->json('seo.canonical');
        $canonicalB = $this->getJson("/api/v1/products/{$b->slug}")->json('seo.canonical');

        $this->assertNotEmpty($canonicalA);
        $this->assertStringContainsString($a->slug, $canonicalA);
        $this->assertNotSame($canonicalA, $canonicalB, 'no two pages share a canonical');
    }
}
