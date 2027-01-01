<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Worlds slice (Brand seq 901, lily): worlds as a managed editorial entity.
 *
 * A world is editorial discovery (a curated story grouping), NOT a
 * collection: collections stay the commercial grouping/offers surface and
 * keep their own table, pivot, and API. Nothing here touches collections,
 * offers, or products.fragrance_family (which stays a pending product
 * field; no navigation or claim is built from it).
 *
 * Publishability is a data invariant, not just a status value: a world
 * missing either title (EN and AR are both mandatory in v1 — no
 * Arabic-only or English-only world), whose hero image source/licence
 * is undocumented or whose hero alt text is missing in either
 * language, or which has no publicly visible (active) products, must
 * not be publishable and must
 * not appear in the public listing. The columns below carry the
 * documentation; App\Models\World enforces the gate on the transition to
 * 'published' and its publiclyVisible() scope re-checks every condition
 * on read, so even a row forced to 'published' outside the model stays
 * hidden until it actually qualifies.
 *
 * Slug guarantee (explicit, Brand seq 921): uniqueness among active
 * worlds is a DATABASE constraint on MySQL 8 — the production and CI
 * database — via the unique index on the generated slug_active column
 * below (IF(deleted_at IS NULL, slug, NULL)); it is not merely an
 * app-level check. If the host ever moves to SQLite, the CASE variant
 * selected in up() below is what must ship there (SQLite has no IF());
 * do not ship the MySQL IF() expression to SQLite, and do not drop the
 * driver branch assuming MySQL forever. The plain non-unique index on
 * slug is lookup-only and does not weaken that constraint.
 *
 * No seed data: worlds start empty and no product is assigned to any
 * world here. Assignments are manual curation by the admin/client with
 * real editorial intent — never invented, never derived from
 * fragrance_family or any other product field.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Soft delete + slug uniqueness (pre-landing fix, Brand seq
        // 909/911; documentation made explicit seq 921): MySQL has no
        // partial unique index, so uniqueness among ACTIVE worlds is
        // enforced by a generated column
        // slug_active = IF(deleted_at IS NULL, slug, NULL) with a
        // unique index — a soft-deleted world's slug_active is NULL
        // (NULLs never collide), so its slug can be reused (and two
        // soft-deleted rows may share a slug), while two active worlds
        // can never share one. On MySQL 8 (production + CI) that unique
        // index is the guarantee: a DB constraint, holding under races
        // and for writers bypassing the model. SQLite/PostgreSQL have
        // no IF(), so the equivalent CASE expression below is what
        // must ship if the host ever moves to SQLite (or PostgreSQL);
        // the semantics (and the unique index) are identical, but the
        // IF() form itself would not run there.
        $driver = DB::connection()->getDriverName();
        $slugActive = $driver === 'mysql'
            ? 'IF(deleted_at IS NULL, slug, NULL)'
            : 'CASE WHEN deleted_at IS NULL THEN slug ELSE NULL END';

        Schema::create('worlds', function (Blueprint $table) use ($slugActive) {
            $table->id();
            // No plain unique on slug: that would block reusing a
            // soft-deleted world's slug forever. See slug_active below.
            // Plain NON-unique index (seq 921) beside the unique
            // slug_active: slug lookups (public show, admin, trashed
            // history) stay indexed without weakening active-only
            // uniqueness.
            $table->string('slug', 160)->index();
            $table->string('title_ar', 190);
            // Nullable so a draft may be incomplete; publishing
            // requires BOTH titles (model gate + public scope).
            $table->string('title_en', 190)->nullable();
            // Editorial description, supplied by the admin/client only.
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            // Hero image + its documentation. All three are required for
            // a world to be publishable (model-enforced); a draft may
            // carry any subset while the admin documents the asset.
            // hero_image_source: where the image came from (photographer,
            // agency, client shoot, ...). hero_image_licence: the licence
            // or permission covering this use, including any required
            // credit line. Free text on purpose: real licences do not
            // fit a fixed vocabulary, and inventing one would fake
            // documentation that does not exist.
            $table->string('hero_image_url', 2048)->nullable();
            $table->string('hero_image_source', 500)->nullable();
            $table->string('hero_image_licence', 500)->nullable();
            // Hero alt text, both languages: required to publish
            // (model gate + public scope), like the titles. Storage is
            // 500; the editorial limit is max 200 chars per language,
            // enforced in WorldRequest validation and the Filament
            // admin (seq 921).
            $table->string('hero_image_alt_ar', 500)->nullable();
            $table->string('hero_image_alt_en', 500)->nullable();
            $table->string('status', 20)->default('draft'); // draft|published
            $table->integer('sort_order')->default(0);
            $table->softDeletes();
            // Generated, never written by the app (not fillable on the
            // model): slug while active, NULL once soft-deleted.
            $table->string('slug_active', 160)->nullable()
                ->storedAs($slugActive)->unique();
            $table->timestamps();
            $table->index(['status', 'sort_order']);
        });

        Schema::create('world_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('world_id')->constrained('worlds')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // Manual curated order within the world (lower first).
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['world_id', 'product_id']);
            $table->index(['product_id', 'sort_order']);
        });

        $this->addCheck('worlds', 'worlds_status_check',
            "status IN ('draft','published')");
    }

    public function down(): void
    {
        Schema::dropIfExists('world_product');
        Schema::dropIfExists('worlds');
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
        // MARKER (not verified): SQLite skips CHECK ALTERs; app validation
        // enforces the same sets there (existing convention).
    }
};
