<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PHASE 05 foundation slice (2027-01-01): collections, product translations,
 * customer addresses, wishlist, order status history.
 *
 * Backward compatibility: products.name_ar/name_en/description_ar/
 * description_en are NOT touched. product_translations is additive and is
 * backfilled from those columns below; reads fall back to the legacy columns
 * (see Product::localized()), so existing rows and code keep working before,
 * during, and after this migration. Dropping the legacy columns is a later,
 * separate decision once every writer writes translations.
 *
 * No commercial data is seeded here: collections start empty (client/admin
 * creates them), notes stay null until real fragrance notes are supplied,
 * and pre-existing orders get NO fabricated history rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collections', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('name_ar', 190);
            $table->string('name_en', 190)->nullable();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            // Nullable until real, licensed imagery exists; never stock
            // imagery presented as the brand's own.
            $table->string('image_url', 2048)->nullable();
            $table->string('status', 20)->default('draft'); // active|disabled|draft
            $table->integer('sort_order')->default(0);
            $table->softDeletes();
            $table->timestamps();
            $table->index(['status', 'sort_order']);
        });

        Schema::create('collection_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained('collections')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->unique(['collection_id', 'product_id']);
            $table->index(['product_id', 'sort_order']);
        });

        Schema::create('product_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->char('locale', 5); // ar|en (phase 0 locales; extend by decision)
            $table->string('name', 190)->nullable();
            $table->text('description')->nullable();
            // Fragrance notes as supplied by the client/admin only.
            // Null = not supplied yet; never invented copy.
            $table->text('notes')->nullable();
            $table->string('seo_title', 255)->nullable();
            $table->string('seo_description', 255)->nullable();
            $table->timestamps();
            $table->unique(['product_id', 'locale']);
            $table->index(['locale', 'name']);
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('label', 60)->nullable(); // e.g. home/work, customer-chosen
            $table->string('recipient_name', 190);
            $table->string('phone', 30);
            $table->string('governorate', 120);
            $table->string('city', 120)->nullable();
            $table->text('address_text');
            $table->string('landmark', 255)->nullable();
            // Exactly one default per user while any address exists.
            // Enforced transactionally in CustomerAddressService (a portable
            // partial unique index is not available on MySQL).
            $table->boolean('is_default')->default(false);
            $table->softDeletes();
            $table->timestamps();
            $table->index(['user_id', 'is_default']);
        });

        Schema::create('wishlist_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            // Variant-aware: null = product-level wish (no size chosen yet).
            // MySQL/SQLite unique indexes treat NULLs as distinct, so the
            // controller additionally dedupes transactionally.
            $table->foreignId('variant_id')->nullable()
                ->constrained('product_variants')->nullOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'product_id', 'variant_id']);
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('order_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('from_status', 30)->nullable(); // null = order placed
            $table->string('to_status', 30);
            $table->foreignId('actor_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            // Append-only: created_at only, no updated_at (model enforces).
            $table->timestamp('created_at')->nullable();
            $table->index(['order_id', 'created_at']);
        });

        $this->addCheck('collections', 'collections_status_check',
            "status IN ('active','disabled','draft')");
        $this->addCheck('product_translations', 'product_translations_locale_check',
            "locale IN ('ar','en')");
        $this->addCheck('order_status_history', 'order_status_history_to_check',
            "to_status IN ('pending_confirmation','confirmed','preparing','shipped','delivered','cancelled')");
        $this->addCheck('order_status_history', 'order_status_history_from_check',
            "from_status IS NULL OR from_status IN ('pending_confirmation','confirmed','preparing','shipped','delivered','cancelled')");

        $this->backfillTranslations();
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_history');
        Schema::dropIfExists('wishlist_items');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('product_translations');
        Schema::dropIfExists('collection_product');
        Schema::dropIfExists('collections');
    }

    /**
     * Copy legacy ar/en columns into translation rows. Idempotent per
     * (product_id, locale) via the unique key + insertOrIgnore, so a
     * re-run after a partial failure does not duplicate or overwrite
     * translations an admin may already have edited.
     */
    private function backfillTranslations(): void
    {
        $now = now();
        DB::table('products')->orderBy('id')->chunkById(200, function ($products) use ($now) {
            $rows = [];
            foreach ($products as $product) {
                $rows[] = [
                    'product_id' => $product->id,
                    'locale' => 'ar',
                    'name' => $product->name_ar,
                    'description' => $product->description_ar,
                    'notes' => null,
                    'seo_title' => null,
                    'seo_description' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if ($product->name_en !== null || $product->description_en !== null) {
                    $rows[] = [
                        'product_id' => $product->id,
                        'locale' => 'en',
                        'name' => $product->name_en,
                        'description' => $product->description_en,
                        'notes' => null,
                        'seo_title' => null,
                        'seo_description' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
            if ($rows !== []) {
                DB::table('product_translations')->insertOrIgnore($rows);
            }
        });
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
