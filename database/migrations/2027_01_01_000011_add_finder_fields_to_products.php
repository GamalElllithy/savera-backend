<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Finder fields slice (Scent Worlds + Finder v1, section 6): adds
 * fragrance_family, intensity and occasion tags to products.
 *
 * Honesty rules, binding:
 * - All three columns are nullable with NO default and NO backfill.
 *   Existing products keep null = "not recorded yet"; the public API
 *   exposes that null and the frontend renders «قيد التسجيل». Nothing
 *   here (or anywhere) guesses a family/intensity/occasion from the
 *   product name or the free-text notes.
 * - Concentration (EDP/EDT/Parfum) is deliberately NOT added: the source
 *   document leaves it to a client decision that has not been made.
 *
 * Storage choice for occasion tags: a JSON array column, not a tag table.
 * The vocabulary is a fixed four-value enum (App\Enums\Occasion), tags
 * have no attributes of their own (no name/description/status to manage,
 * unlike collections which earned their pivot in PHASE 05), they are
 * always read together with the product, and filtering uses
 * whereJsonContains, which Laravel supports on MySQL/SQLite/PostgreSQL.
 * The known cost: no portable index on JSON containment, so occasion
 * filtering is a scan over active products — acceptable at catalogue
 * scale, and the migration path if tag analytics or a large catalogue
 * ever needs it is a product_occasion pivot backfilled from this column.
 * fragrance_family/intensity are plain string columns (enum-cast in the
 * model) with composite (status, field) indexes matching the public
 * search shape (active only + one field).
 *
 * CHECK constraints mirror the enum vocabularies on MySQL/PostgreSQL,
 * following the PHASE 05 convention; SQLite skips the ALTER and relies
 * on application validation (FormRequests + model enum casts), which is
 * the same enforcement the rest of this codebase uses there. The value
 * lists are hardcoded here rather than read from the enums so a future
 * vocabulary change cannot silently rewrite this migration's meaning;
 * widening the vocabulary ships its own migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('fragrance_family', 40)->nullable();
            $table->string('intensity', 20)->nullable();
            // Null = not recorded yet; [] = recorded as "no occasion
            // tags" (admin cleared them). The API keeps the distinction.
            $table->json('occasion_tags')->nullable();
            $table->index(['status', 'fragrance_family'], 'products_status_family_index');
            $table->index(['status', 'intensity'], 'products_status_intensity_index');
        });

        $this->addCheck('products_fragrance_family_check',
            "fragrance_family IS NULL OR fragrance_family IN "
            ."('smoke_resin','white_floral','woody_leather','citrus_mineral','musk','gourmand')");
        $this->addCheck('products_intensity_check',
            "intensity IS NULL OR intensity IN ('light','medium','strong')");
    }

    public function down(): void
    {
        // Dropping the columns removes their CHECK constraints with them
        // on MySQL/PostgreSQL; indexes go first so SQLite can drop the
        // columns without an index still referencing them.
        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_status_family_index');
            $table->dropIndex('products_status_intensity_index');
        });
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['fragrance_family', 'intensity', 'occasion_tags']);
        });
    }

    private function addCheck(string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE products ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
        // MARKER (not verified): SQLite skips CHECK ALTERs; app validation
        // enforces the same sets there (existing convention).
    }
};
