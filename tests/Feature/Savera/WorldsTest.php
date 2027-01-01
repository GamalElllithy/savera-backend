<?php

namespace Tests\Feature\Savera;

use App\Http\Requests\Api\V1\WorldRequest;
use App\Models\Collection;
use App\Models\Product;
use App\Models\World;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Support\SaveraFixtures;
use Tests\TestCase;

/**
 * Worlds slice (Brand seq 901): worlds as a managed editorial entity.
 * Defined-not-run locally (no PHP in the authoring environment);
 * run on Jody/CI before any gate claim.
 *
 * Binding rules under test: draft hidden; empty world hidden and
 * unpublishable; hero-undocumented world hidden and unpublishable;
 * both titles (EN+AR) and hero alt text (EN+AR, max 200 chars per
 * language) mandatory to publish
 * with no cross-language title fallback; slug reusable after soft
 * delete, two soft-deleted rows may share a slug, but slug is unique
 * among active worlds (DB constraint, readable
 * editor error); "visible to public now" from the public scope,
 * computed in the listing query (no query per row in admin);
 * pagination over the public scope counts only publicly visible
 * worlds in its total (hidden rows never inflate it, seq 932);
 * id as final ordering tiebreaker; no pre-publish preview;
 * curated pivot order respected; collections untouched (commercial
 * grouping stays separate from editorial worlds); fragrance_family
 * creates no world, filter, or claim. All titles/images below are test
 * fixtures — no real world, product assignment, or licence is invented.
 */
class WorldsTest extends TestCase
{
    use RefreshDatabase;
    use SaveraFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSavera();
    }

    /** Draft world with documented hero by default; publish explicitly. */
    private function makeWorld(array $overrides = []): World
    {
        return World::query()->create(array_merge([
            'slug' => 'fixture-world-'.Str::random(6),
            'title_ar' => 'عالم تجريبي',
            'title_en' => 'Fixture World',
            'description_ar' => 'وصف تحريري تجريبي',
            'description_en' => 'Fixture editorial description',
            'hero_image_url' => 'https://example.test/fixture-hero.jpg',
            'hero_image_source' => 'Fixture source (test only)',
            'hero_image_licence' => 'Fixture licence (test only)',
            'hero_image_alt_ar' => 'نص بديل تجريبي',
            'hero_image_alt_en' => 'Fixture hero alt text',
            'status' => 'draft',
        ], $overrides));
    }

    private function makeActiveProductIn(World $world, int $sortOrder = 0, array $overrides = []): Product
    {
        $product = $this->makeProduct($overrides);
        $this->makeVariant($product);
        $world->products()->attach($product->id, ['sort_order' => $sortOrder]);

        return $product;
    }

    /** A world that legitimately qualifies for the public listing. */
    private function makePublishedWorld(array $overrides = []): World
    {
        $world = $this->makeWorld($overrides);
        $this->makeActiveProductIn($world);
        $world->publish();

        return $world->fresh();
    }

    /**
     * Simulate a row forced to 'published' outside the model (manual SQL,
     * legacy data, a future writer bug): the public listing must still
     * hide it until it actually qualifies.
     */
    private function forcePublished(World $world): void
    {
        $world->forceFill(['status' => 'published'])->saveQuietly();
    }

    public function test_worlds_start_empty_nothing_seeded_or_assigned(): void
    {
        $this->assertSame(0, World::query()->count());
        $this->assertSame(0, DB::table('world_product')->count());

        // Pin locale: test client Accept-Language is en by default,
        // and the resolver correctly honours it over the ar default.
        $this->getJson('/api/v1/worlds?locale=ar')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('locale', 'ar');
    }

    public function test_draft_world_is_hidden_from_index_and_show(): void
    {
        $draft = $this->makeWorld();
        $this->makeActiveProductIn($draft);

        $this->getJson('/api/v1/worlds')
            ->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/v1/worlds/{$draft->slug}")
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson('/api/v1/worlds/does-not-exist')
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_published_documented_non_empty_world_is_listed_and_shown(): void
    {
        $world = $this->makePublishedWorld();

        $this->getJson('/api/v1/worlds?locale=en')
            ->assertOk()
            ->assertJsonPath('locale', 'en')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $world->slug)
            ->assertJsonPath('data.0.title', 'Fixture World')
            ->assertJsonPath('data.0.hero_image_source', 'Fixture source (test only)')
            ->assertJsonPath('data.0.hero_image_licence', 'Fixture licence (test only)')
            ->assertJsonPath('data.0.products_count', 1);

        // Pin ar: unpinned, the test client Accept-Language (en)
        // correctly yields the English exact-locale title.
        $this->getJson("/api/v1/worlds/{$world->slug}?locale=ar")
            ->assertOk()
            ->assertJsonPath('data.title', 'عالم تجريبي')
            ->assertJsonCount(1, 'data.products');
    }

    public function test_empty_world_cannot_be_published(): void
    {
        $world = $this->makeWorld();

        $this->assertSame([World::REASON_EMPTY], $world->publishabilityReasons());
        $this->assertFalse($world->isPublishable());

        try {
            $world->publish();
            $this->fail('Publishing an empty world must be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString(World::REASON_EMPTY, $e->getMessage());
        }
        $this->assertSame('draft', $world->fresh()->status);
    }

    public function test_world_with_only_inactive_products_counts_as_empty(): void
    {
        $world = $this->makeWorld();
        $hidden = $this->makeProduct(['status' => 'draft']);
        $this->makeVariant($hidden);
        $world->products()->attach($hidden->id);

        $this->assertSame([World::REASON_EMPTY], $world->publishabilityReasons());

        $this->expectException(DomainException::class);
        $world->publish();
    }

    public function test_empty_world_forced_published_stays_hidden(): void
    {
        $world = $this->makeWorld();
        $this->forcePublished($world);

        $this->getJson('/api/v1/worlds')
            ->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/v1/worlds/{$world->slug}")
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_undocumented_hero_world_cannot_be_published(): void
    {
        foreach ([
            ['hero_image_url' => null],
            ['hero_image_source' => null],
            ['hero_image_licence' => null],
            ['hero_image_source' => ''],
            ['hero_image_licence' => '   '],
        ] as $undocumented) {
            $world = $this->makeWorld($undocumented);
            $this->makeActiveProductIn($world);

            $this->assertFalse($world->hasDocumentedHeroImage());
            $this->assertSame(
                [World::REASON_HERO_UNDOCUMENTED],
                $world->publishabilityReasons()
            );

            try {
                $world->publish();
                $this->fail('Publishing an undocumented-hero world must be refused.');
            } catch (DomainException $e) {
                $this->assertStringContainsString(
                    World::REASON_HERO_UNDOCUMENTED, $e->getMessage()
                );
            }
            $this->assertSame('draft', $world->fresh()->status);
        }
    }

    public function test_undocumented_hero_world_forced_published_stays_hidden(): void
    {
        foreach ([
            ['hero_image_url' => null],
            ['hero_image_source' => null],
            ['hero_image_licence' => null],
            ['hero_image_source' => '   '],
        ] as $undocumented) {
            $world = $this->makeWorld($undocumented);
            $this->makeActiveProductIn($world);
            $this->forcePublished($world);

            $this->getJson("/api/v1/worlds/{$world->slug}")
                ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        }

        $this->getJson('/api/v1/worlds')
            ->assertOk()->assertJsonPath('data', []);
    }

    public function test_world_cannot_be_created_directly_as_published(): void
    {
        // No products can be curated before the record exists, so a
        // create-as-published is always an empty world.
        $this->expectException(DomainException::class);

        $this->makeWorld(['status' => 'published']);
    }

    public function test_stripping_hero_documentation_from_published_world_is_refused(): void
    {
        $world = $this->makePublishedWorld();

        try {
            $world->update(['hero_image_licence' => null]);
            $this->fail('Stripping hero documentation must be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString(
                World::REASON_HERO_UNDOCUMENTED, $e->getMessage()
            );
        }
        $this->assertSame(
            'Fixture licence (test only)',
            $world->fresh()->hero_image_licence
        );
    }

    public function test_published_world_hides_when_last_active_product_leaves(): void
    {
        $world = $this->makeWorld();
        $product = $this->makeActiveProductIn($world);
        $world->publish();

        $this->getJson('/api/v1/worlds')->assertOk()->assertJsonCount(1, 'data');

        // Detach: status stays 'published' but the listing hides it.
        $world->products()->detach($product->id);
        $this->assertSame('published', $world->fresh()->status);
        $this->getJson('/api/v1/worlds')->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/v1/worlds/{$world->slug}")->assertStatus(404);

        // Re-attach, then disable the product instead: hidden again.
        $world->products()->attach($product->id);
        $this->getJson('/api/v1/worlds')->assertOk()->assertJsonCount(1, 'data');
        $product->update(['status' => 'disabled']);
        $this->getJson('/api/v1/worlds')->assertOk()->assertJsonPath('data', []);
    }

    public function test_curated_pivot_order_is_respected_and_inactive_excluded(): void
    {
        $world = $this->makeWorld();
        $first = $this->makeActiveProductIn($world, 10, ['name_ar' => 'الأول']);
        $second = $this->makeActiveProductIn($world, 20, ['name_ar' => 'الثاني']);
        $third = $this->makeActiveProductIn($world, 30, ['name_ar' => 'الثالث']);
        $hidden = $this->makeProduct(['status' => 'draft']);
        $this->makeVariant($hidden);
        // Attached first in curated order, but inactive: never served.
        $world->products()->attach($hidden->id, ['sort_order' => 0]);
        $world->publish();

        $this->getJson("/api/v1/worlds/{$world->slug}")
            ->assertOk()
            ->assertJsonPath('data.products_count', 3)
            ->assertJsonCount(3, 'data.products')
            ->assertJsonPath('data.products.0.slug', $first->slug)
            ->assertJsonPath('data.products.1.slug', $second->slug)
            ->assertJsonPath('data.products.2.slug', $third->slug);

        // Re-curating the pivot order changes the served order.
        $world->products()->updateExistingPivot($third->id, ['sort_order' => 5]);
        $this->getJson("/api/v1/worlds/{$world->slug}")
            ->assertOk()
            ->assertJsonPath('data.products.0.slug', $third->slug)
            ->assertJsonPath('data.products.1.slug', $first->slug)
            ->assertJsonPath('data.products.2.slug', $second->slug);
    }

    public function test_worlds_index_ordered_by_sort_order(): void
    {
        $later = $this->makePublishedWorld(['sort_order' => 20]);
        $earlier = $this->makePublishedWorld(['sort_order' => 10]);

        $this->getJson('/api/v1/worlds')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', $earlier->slug)
            ->assertJsonPath('data.1.slug', $later->slug);
    }

    public function test_worlds_index_ties_break_by_id(): void
    {
        $first = $this->makePublishedWorld(['sort_order' => 10]);
        $second = $this->makePublishedWorld(['sort_order' => 10]);
        $this->assertLessThan($second->id, $first->id);

        $this->getJson('/api/v1/worlds')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.slug', $first->slug)
            ->assertJsonPath('data.1.slug', $second->slug);
    }

    public function test_product_pivot_ties_break_by_id(): void
    {
        $world = $this->makeWorld();
        $lower = $this->makeProduct(['sort_order' => 0]);
        $this->makeVariant($lower);
        $higher = $this->makeProduct(['sort_order' => 0]);
        $this->makeVariant($higher);
        $this->assertLessThan($higher->id, $lower->id);
        // Attached in reverse id order with identical pivot and
        // product sort_order: served order is id ascending.
        $world->products()->attach($higher->id, ['sort_order' => 5]);
        $world->products()->attach($lower->id, ['sort_order' => 5]);
        $world->publish();

        $this->getJson("/api/v1/worlds/{$world->slug}")
            ->assertOk()
            ->assertJsonPath('data.products.0.slug', $lower->slug)
            ->assertJsonPath('data.products.1.slug', $higher->slug);

        // Product -> worlds ordering ties break by world id too.
        $other = $this->makeWorld();
        $lower->worlds()->attach($other->id, ['sort_order' => 5]);
        $this->assertSame(
            [$world->id, $other->id],
            $lower->worlds()->get()->pluck('id')->map(fn ($id) => (int) $id)->all()
        );
    }

    public function test_both_titles_are_mandatory_to_publish_no_fallback(): void
    {
        // Arabic-only, English-only (blank Arabic), and whitespace
        // titles are all unpublishable in v1.
        foreach ([
            ['title_en' => null],
            ['title_en' => '   '],
            ['title_ar' => ''],
        ] as $incomplete) {
            $world = $this->makeWorld($incomplete);
            $this->makeActiveProductIn($world);

            $this->assertFalse($world->hasBothTitles());
            $this->assertSame(
                [World::REASON_TITLES_INCOMPLETE],
                $world->publishabilityReasons()
            );
            try {
                $world->publish();
                $this->fail('Publishing without both titles must be refused.');
            } catch (DomainException $e) {
                $this->assertStringContainsString(
                    World::REASON_TITLES_INCOMPLETE, $e->getMessage()
                );
            }
            $this->assertSame('draft', $world->fresh()->status);

            // Forced to published outside the model: still hidden in
            // both locales — the Arabic title is never served in
            // place of the missing English one (and vice versa).
            $this->forcePublished($world);
            $this->getJson("/api/v1/worlds/{$world->slug}?locale=en")
                ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
            $this->getJson("/api/v1/worlds/{$world->slug}?locale=ar")
                ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        }
        $this->getJson('/api/v1/worlds')->assertOk()->assertJsonPath('data', []);

        // Title reads are exact-locale: no cross-language fallback.
        $arabicOnly = $this->makeWorld(['title_en' => null]);
        $this->assertSame('عالم تجريبي', $arabicOnly->localized('title', 'ar'));
        $this->assertNull($arabicOnly->localized('title', 'en'));
    }

    public function test_hero_alt_text_both_languages_mandatory_to_publish(): void
    {
        foreach ([
            ['hero_image_alt_ar' => null],
            ['hero_image_alt_en' => null],
            ['hero_image_alt_en' => '   '],
        ] as $missingAlt) {
            $world = $this->makeWorld($missingAlt);
            $this->makeActiveProductIn($world);

            $this->assertFalse($world->hasHeroAltText());
            $this->assertSame(
                [World::REASON_HERO_ALT_MISSING],
                $world->publishabilityReasons()
            );
            try {
                $world->publish();
                $this->fail('Publishing without hero alt text must be refused.');
            } catch (DomainException $e) {
                $this->assertStringContainsString(
                    World::REASON_HERO_ALT_MISSING, $e->getMessage()
                );
            }
            $this->assertSame('draft', $world->fresh()->status);

            $this->forcePublished($world);
            $this->getJson("/api/v1/worlds/{$world->slug}")
                ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        }
        $this->getJson('/api/v1/worlds')->assertOk()->assertJsonPath('data', []);

        // With both alt texts the world publishes and serves the
        // exact-locale alt (no cross-language fallback).
        $world = $this->makePublishedWorld();
        $this->getJson("/api/v1/worlds/{$world->slug}?locale=en")
            ->assertOk()
            ->assertJsonPath('data.hero_image_alt', 'Fixture hero alt text')
            ->assertJsonPath('data.hero_image_alt_ar', 'نص بديل تجريبي')
            ->assertJsonPath('data.hero_image_alt_en', 'Fixture hero alt text');
        $this->getJson("/api/v1/worlds/{$world->slug}?locale=ar")
            ->assertOk()
            ->assertJsonPath('data.hero_image_alt', 'نص بديل تجريبي');
    }

    public function test_stripping_title_or_alt_from_published_world_is_refused(): void
    {
        $world = $this->makePublishedWorld();

        try {
            $world->update(['title_en' => null]);
            $this->fail('Stripping a title must be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString(
                World::REASON_TITLES_INCOMPLETE, $e->getMessage()
            );
        }
        try {
            $world->fresh()->update(['hero_image_alt_ar' => null]);
            $this->fail('Stripping hero alt text must be refused.');
        } catch (DomainException $e) {
            $this->assertStringContainsString(
                World::REASON_HERO_ALT_MISSING, $e->getMessage()
            );
        }
        $this->assertSame('Fixture World', $world->fresh()->title_en);
        $this->assertSame('نص بديل تجريبي', $world->fresh()->hero_image_alt_ar);
    }

    public function test_slug_can_be_reused_after_soft_delete(): void
    {
        $first = $this->makeWorld(['slug' => 'reusable-world']);
        $first->delete(); // soft delete: slug_active becomes NULL
        $this->assertSoftDeleted($first);
        $this->assertNull($first->fresh()->slug_active);

        // Creating the same slug again succeeds.
        $second = $this->makeWorld(['slug' => 'reusable-world']);
        $this->assertSame('reusable-world', $second->fresh()->slug_active);
        $this->assertSame(1, World::query()->where('slug', 'reusable-world')->count());
        $this->assertSame(
            2,
            World::withTrashed()->where('slug', 'reusable-world')->count()
        );
    }

    public function test_two_soft_deleted_worlds_with_same_slug_coexist(): void
    {
        // Both rows soft-deleted: both slug_active values are NULL, and
        // NULLs never collide under the unique index — the rows
        // coexist (seq 921), and the slug is still free for a new
        // active world afterwards.
        $first = $this->makeWorld(['slug' => 'twice-deleted-world']);
        $first->delete();
        $second = $this->makeWorld(['slug' => 'twice-deleted-world']);
        $second->delete();

        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNull($first->fresh()->slug_active);
        $this->assertNull($second->fresh()->slug_active);
        $this->assertSame(
            2,
            DB::table('worlds')
                ->where('slug', 'twice-deleted-world')
                ->whereNull('slug_active')
                ->count()
        );
        $this->assertSame(
            0, World::query()->where('slug', 'twice-deleted-world')->count()
        );
        $this->assertSame(
            2,
            World::withTrashed()->where('slug', 'twice-deleted-world')->count()
        );

        $third = $this->makeWorld(['slug' => 'twice-deleted-world']);
        $this->assertSame('twice-deleted-world', $third->fresh()->slug_active);
        $this->assertSame(
            1, World::query()->where('slug', 'twice-deleted-world')->count()
        );
    }

    public function test_duplicate_active_slug_fails_by_db_constraint_readably(): void
    {
        $this->makeWorld(['slug' => 'taken-active-world']);

        // Through the model: the DB unique constraint on slug_active
        // refuses, surfaced as an understandable editor error, not a
        // raw database error.
        try {
            $this->makeWorld(['slug' => 'taken-active-world']);
            $this->fail('A second active world with the same slug must be refused.');
        } catch (ValidationException $e) {
            $message = implode(' ', $e->errors()['slug'] ?? []);
            $this->assertStringContainsString('slug', $message);
            $this->assertStringNotContainsString('SQLSTATE', $message);
            $this->assertStringNotContainsString('Duplicate entry', $message);
            $this->assertStringNotContainsString('UNIQUE constraint', $message);
        }
        $this->assertSame(
            1, World::query()->where('slug', 'taken-active-world')->count()
        );

        // Bypassing the model entirely, the constraint itself holds.
        $this->expectException(QueryException::class);
        DB::table('worlds')->insert([
            'slug' => 'taken-active-world',
            'title_ar' => 'عالم تجريبي',
        ]);
    }

    public function test_visible_to_public_now_comes_from_public_scope(): void
    {
        $draft = $this->makeWorld();
        $this->makeActiveProductIn($draft);
        $this->assertFalse($draft->isVisibleToPublicNow());

        $world = $this->makeWorld();
        $product = $this->makeActiveProductIn($world);
        $world->publish();
        $this->assertTrue($world->fresh()->isVisibleToPublicNow());
        $this->assertTrue($world->fresh()->isPubliclyVisible());

        // Auto-hide is not silent: status stays published, but the
        // admin column's value (this method, same scope) flips false.
        $world->products()->detach($product->id);
        $this->assertSame('published', $world->fresh()->status);
        $this->assertFalse($world->fresh()->isVisibleToPublicNow());
        $this->assertFalse($world->fresh()->isPubliclyVisible());

        // The admin table reads the same value computed IN the listing
        // query (withVisibleToPublicNow subquery reusing
        // publiclyVisible() verbatim, seq 921) — not a query per row.
        // It must agree with the single-record method in every state.
        $rows = World::query()->withVisibleToPublicNow()
            ->whereIn('id', [$draft->id, $world->id])
            ->get()->keyBy('id');
        $this->assertFalse((bool) $rows[$draft->id]->visible_to_public_now);
        $this->assertFalse((bool) $rows[$world->id]->visible_to_public_now);

        $world->products()->attach($product->id);
        $rows = World::query()->withVisibleToPublicNow()
            ->whereIn('id', [$draft->id, $world->id])
            ->get()->keyBy('id');
        $this->assertFalse((bool) $rows[$draft->id]->visible_to_public_now);
        $this->assertTrue((bool) $rows[$world->id]->visible_to_public_now);
        $this->assertSame(
            $world->fresh()->isVisibleToPublicNow(),
            (bool) $rows[$world->id]->visible_to_public_now
        );
    }

    public function test_public_worlds_pagination_total_counts_only_visible_worlds(): void
    {
        // Seq 932: paginating the public scope (publiclyVisible(),
        // incl. its whereHas-activeProducts subquery, together with
        // the withVisibleToPublicNow() IN-subquery) must count only
        // publicly visible worlds in the paginator total — hidden
        // rows must not inflate total/last_page. 3 visible of 5.
        $visible = [
            $this->makePublishedWorld(),
            $this->makePublishedWorld(),
            $this->makePublishedWorld(),
        ];

        // Hidden 1: draft, even though otherwise complete.
        $draft = $this->makeWorld();
        $this->makeActiveProductIn($draft);

        // Hidden 2: forced to 'published' outside the model but empty,
        // so the read-side scope still hides it.
        $emptyForced = $this->makeWorld();
        $this->forcePublished($emptyForced);

        $this->assertSame(5, World::query()->count());

        $page = World::query()
            ->publiclyVisible()
            ->withVisibleToPublicNow()
            ->orderBy('sort_order')->orderBy('id')
            ->paginate(10);

        $this->assertSame(3, $page->total());
        $this->assertSame(1, $page->lastPage());
        $this->assertCount(3, $page->items());
        $this->assertSame(
            collect($visible)->pluck('slug')->all(),
            collect($page->items())->pluck('slug')->all()
        );
        foreach ($page->items() as $item) {
            $this->assertTrue((bool) $item->visible_to_public_now);
        }
    }

    public function test_no_pre_publish_preview_in_v1(): void
    {
        // The public 404 covers draft worlds however asked; there is
        // no preview parameter/route in v1.
        $draft = $this->makeWorld();
        $this->makeActiveProductIn($draft);

        $this->getJson("/api/v1/worlds/{$draft->slug}?preview=1")
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
        $this->getJson("/api/v1/worlds/{$draft->slug}?preview=true&locale=en")
            ->assertStatus(404)->assertJsonPath('error.code', 'NOT_FOUND');
    }

    public function test_collections_are_untouched_by_worlds(): void
    {
        $collection = Collection::query()->create([
            'slug' => 'fixture-collection-'.Str::random(6),
            'name_ar' => 'مجموعة تجريبية',
            'name_en' => 'Fixture Collection',
            'status' => 'active',
        ]);
        $inBoth = $this->makeProduct();
        $this->makeVariant($inBoth);
        $collection->products()->attach($inBoth->id, ['sort_order' => 1]);
        $collectionPivotBefore = DB::table('collection_product')->count();

        $world = $this->makeWorld();
        $world->products()->attach($inBoth->id, ['sort_order' => 7]);
        $worldOnly = $this->makeActiveProductIn($world, 8);
        $world->publish();

        // World curation neither creates nor rewrites collection rows,
        // and the world-only product does not leak into the collection.
        $this->assertSame($collectionPivotBefore, DB::table('collection_product')->count());
        $this->assertSame(1, Collection::query()->count());

        $this->getJson("/api/v1/collections/{$collection->slug}")
            ->assertOk()
            ->assertJsonPath('data.products_count', 1)
            ->assertJsonCount(1, 'data.products')
            ->assertJsonPath('data.products.0.slug', $inBoth->slug);

        $this->getJson("/api/v1/worlds/{$world->slug}")
            ->assertOk()
            ->assertJsonPath('data.products_count', 2)
            ->assertJsonPath('data.products.0.slug', $inBoth->slug)
            ->assertJsonPath('data.products.1.slug', $worldOnly->slug);

        // The two listings stay separate surfaces.
        $this->getJson('/api/v1/collections')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $collection->slug);
        $this->getJson('/api/v1/worlds')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.slug', $world->slug);
    }

    public function test_fragrance_family_creates_no_world_or_claim(): void
    {
        // fragrance_family is a pending product field: recording it must
        // not conjure a world, a listing entry, or a world-level claim.
        $product = $this->makeProduct(['fragrance_family' => 'smoke_resin']);
        $this->makeVariant($product);

        $this->assertSame(0, World::query()->count());
        $this->assertSame(0, $product->worlds()->count());
        $this->getJson('/api/v1/worlds')
            ->assertOk()->assertJsonPath('data', []);

        // Even inside a real published world, the world payload itself
        // carries no fragrance-family key or derived claim.
        $world = $this->makeWorld();
        $world->products()->attach($product->id);
        $world->publish();

        $response = $this->getJson("/api/v1/worlds/{$world->slug}")->assertOk();
        $this->assertArrayNotHasKey('fragrance_family', $response->json('data'));
    }

    public function test_world_request_rules_and_publish_gate(): void
    {
        $request = new WorldRequest;

        // Bad slug rejected; duplicate slug rejected.
        $existing = $this->makeWorld(['slug' => 'taken-world']);
        $validator = Validator::make(
            ['slug' => 'Bad Slug!', 'title_ar' => 'x'],
            $request->rules()
        );
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('slug', $validator->errors()->toArray());

        $validator = Validator::make(
            ['slug' => 'taken-world', 'title_ar' => 'x'],
            $request->rules()
        );
        $this->assertTrue($validator->fails());

        // Draft without hero documentation is fine (work in progress).
        $validator = Validator::make(
            ['slug' => 'draft-world', 'title_ar' => 'x', 'status' => 'draft'],
            $request->rules()
        );
        $this->assertTrue($validator->passes());

        // Publishing without documented hero fails validation.
        $publish = WorldRequest::create('/admin/worlds', 'POST', [
            'slug' => 'publish-world', 'title_ar' => 'x', 'status' => 'published',
        ]);
        $validator = Validator::make($publish->all(), $publish->rules());
        $publish->withValidator($validator);
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('status', $validator->errors()->toArray());

        // Publishing with documented hero but an explicitly empty
        // product list fails validation too.
        $emptyPublish = WorldRequest::create('/admin/worlds', 'POST', [
            'slug' => 'empty-world', 'title_ar' => 'x', 'title_en' => 'x',
            'status' => 'published',
            'hero_image_url' => 'https://example.test/hero.jpg',
            'hero_image_source' => 'Fixture source',
            'hero_image_licence' => 'Fixture licence',
            'hero_image_alt_ar' => 'x', 'hero_image_alt_en' => 'x',
            'products' => [],
        ]);
        $validator = Validator::make($emptyPublish->all(), $emptyPublish->rules());
        $emptyPublish->withValidator($validator);
        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('products', $validator->errors()->toArray());

        // Publishing without both titles, or without hero alt text in
        // both languages, fails validation even with documented hero.
        foreach ([
            // No English title.
            ['title_ar' => 'x', 'hero_image_alt_ar' => 'x', 'hero_image_alt_en' => 'x'],
            // No English alt text.
            ['title_ar' => 'x', 'title_en' => 'x', 'hero_image_alt_ar' => 'x'],
        ] as $i => $incomplete) {
            $incompletePublish = WorldRequest::create('/admin/worlds', 'POST', array_merge([
                'slug' => 'incomplete-world-'.$i, 'status' => 'published',
                'hero_image_url' => 'https://example.test/hero.jpg',
                'hero_image_source' => 'Fixture source',
                'hero_image_licence' => 'Fixture licence',
            ], $incomplete));
            $validator = Validator::make(
                $incompletePublish->all(), $incompletePublish->rules()
            );
            $incompletePublish->withValidator($validator);
            $this->assertTrue($validator->fails());
            $this->assertArrayHasKey('status', $validator->errors()->toArray());
        }

        // Hero alt text: max 200 chars per language (seq 921), in
        // each language independently — 201 fails, 200 passes. The
        // Arabic case counts characters, not bytes.
        foreach (['hero_image_alt_ar', 'hero_image_alt_en'] as $altField) {
            $tooLong = $altField === 'hero_image_alt_ar'
                ? str_repeat('ع', 201)
                : str_repeat('a', 201);
            $validator = Validator::make(
                ['slug' => 'alt-world', 'title_ar' => 'x', $altField => $tooLong],
                $request->rules()
            );
            $this->assertTrue($validator->fails());
            $this->assertArrayHasKey($altField, $validator->errors()->toArray());

            $atLimit = $altField === 'hero_image_alt_ar'
                ? str_repeat('ع', 200)
                : str_repeat('a', 200);
            $validator = Validator::make(
                ['slug' => 'alt-world', 'title_ar' => 'x', $altField => $atLimit],
                $request->rules()
            );
            $this->assertTrue($validator->passes());
        }

        // Slug rule ignores soft-deleted worlds (reuse allowed) while
        // still rejecting a slug held by an active world (above).
        $deleted = $this->makeWorld(['slug' => 'deleted-world']);
        $deleted->delete();
        $validator = Validator::make(
            ['slug' => 'deleted-world', 'title_ar' => 'x'],
            $request->rules()
        );
        $this->assertTrue($validator->passes());

        // Curated product pairs validate against real products.
        $product = $this->makeProduct();
        $validator = Validator::make(
            [
                'slug' => 'curated-world', 'title_ar' => 'x',
                'products' => [['product_id' => $product->id, 'sort_order' => 3]],
            ],
            $request->rules()
        );
        $this->assertTrue($validator->passes());
    }

    public function test_world_request_authorize_admin_only(): void
    {
        $admin = $this->makeUser('admin');
        $customer = $this->makeUser('customer');
        $staff = $this->makeUser('staff');

        foreach ([[$admin, true], [$customer, false], [$staff, false]] as [$user, $expected]) {
            $asUser = WorldRequest::create('/admin/worlds', 'POST');
            $asUser->setUserResolver(fn () => $user);
            $this->assertSame($expected, $asUser->authorize());
        }
    }
}
