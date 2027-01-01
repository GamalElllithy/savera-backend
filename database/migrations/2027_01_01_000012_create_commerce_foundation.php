<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Commerce slice (Brand seq 681 direction): payment abstraction records,
 * shipping pickup readiness, WhatsApp order path support, product reviews
 * with moderation, and a journal (articles/categories).
 *
 * Honesty rules, binding (same as every earlier slice):
 * - No client input is invented here: no payment provider, no gateway
 *   keys, no shipping fee, no pickup address, no WhatsApp number, no
 *   brand name. Tables ship empty; settings placeholders stay null until
 *   the client/operations record real values (see SettingsRepository::
 *   MISSING_CLIENT_INPUT_KEYS additions in this slice).
 * - orders.payment_method / delivery_method are nullable with NO default
 *   and NO backfill: null = "not recorded" for orders placed before this
 *   slice (or before the customer picks a method), never a guessed
 *   'cod'/'delivery'.
 * - payments.amount is always the server-computed order grand_total at
 *   intent time; an intent cannot be created while the total is not
 *   final (shipping unknown), so no payment row ever carries an
 *   invented or provisional amount.
 * - product_reviews.verified_purchase defaults false and is only set by
 *   ReviewService when order evidence checks out; the column alone never
 *   proves anything.
 * - Journal tables ship empty. Nothing seeds articles, categories, or
 *   reviews — no fake social proof, no placeholder content presented as
 *   real.
 *
 * CHECK constraints mirror the app vocabularies on MySQL/PostgreSQL,
 * following the PHASE 05 / finder-fields convention; SQLite skips the
 * ALTER and relies on application validation. Value lists are hardcoded
 * here so a future vocabulary change cannot silently rewrite this
 * migration's meaning; widening a vocabulary ships its own migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // cod|manual today; a real gateway key joins this vocabulary
            // only when the client chooses a provider (own migration).
            $table->string('payment_method', 40)->nullable();
            // delivery|pickup; null = not recorded yet.
            $table->string('delivery_method', 20)->nullable();
        });
        $this->addCheck('orders', 'orders_payment_method_check',
            "payment_method IS NULL OR payment_method IN ('cod','manual')");
        $this->addCheck('orders', 'orders_delivery_method_check',
            "delivery_method IS NULL OR delivery_method IN ('delivery','pickup')");

        // Pickup is a delivery_method, not a shipping_status, so the
        // existing shipping_status vocabulary is untouched. Zones gain an
        // English name to mirror the *_ar/*_en pattern used by
        // collections/journal; null until operations record one.
        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->string('name_en', 190)->nullable();
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            // Financial record: an order with payments cannot be deleted
            // out from under them (restrict, like stock_movements).
            $table->foreignId('order_id')->constrained('orders')->restrictOnDelete();
            // Driver key: cod|manual today (see PaymentDriverRegistry).
            $table->string('provider', 40);
            $table->string('method', 40);
            // pending|paid|failed|cancelled|refunded (PaymentService).
            $table->string('status', 20)->default('pending');
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3)->default('EGP');
            // Provider-side reference once a real gateway exists; null for
            // COD/manual. Unique per provider when present (NULLs do not
            // collide on MySQL/PostgreSQL/SQLite unique indexes).
            $table->string('provider_reference', 190)->nullable();
            // Client-supplied idempotency key for intent creation,
            // owner-scoped by the service (same key + different payload
            // is a 409, never a second payment).
            $table->string('idempotency_key', 128)->nullable()->unique();
            // Redacted driver metadata only — never secrets, never raw
            // callback payloads (payment_events stores hashes for that).
            $table->json('metadata')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['order_id', 'status']);
            $table->unique(['provider', 'provider_reference']);
        });
        $this->addCheck('payments', 'payments_status_check',
            "status IN ('pending','paid','failed','cancelled','refunded')");
        $this->addCheck('payments', 'payments_amount_check', 'amount >= 0');

        // Append-only payment trail, mirroring order_status_history:
        // written in the same transaction as every status change, so a
        // transition can never exist without its history row.
        Schema::create('payment_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_id')->constrained('payments')->cascadeOnDelete();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('from_status', 20)->nullable(); // null = intent created
            $table->string('to_status', 20);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            // customer|admin|callback|system — who/what moved the state.
            $table->string('source', 20);
            $table->string('note', 500)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['order_id', 'created_at']);
        });
        $this->addCheck('payment_status_history', 'payment_history_source_check',
            "source IN ('customer','admin','callback','system')");

        Schema::create('product_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Evidence order for verified_purchase; set only when the
            // order actually contains the product and passed the owner/
            // phone check. Null otherwise — never guessed.
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('author_name', 190);
            // Moderation contact only; never exposed by the public API.
            $table->string('author_email', 190)->nullable();
            $table->unsignedTinyInteger('rating'); // 1..5, CHECK + validation
            // Submitted language; copy lands in the matching *_ar/*_en
            // columns so an admin translation can be added later without
            // overwriting the customer's own words.
            $table->string('locale', 5)->default('ar');
            $table->string('title_ar', 190)->nullable();
            $table->string('title_en', 190)->nullable();
            $table->text('body_ar')->nullable();
            $table->text('body_en')->nullable();
            // pending|approved|rejected — public API returns approved only.
            $table->string('status', 20)->default('pending');
            $table->boolean('verified_purchase')->default(false);
            $table->foreignId('moderated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('moderated_at')->nullable();
            // Admin-only moderation note; never exposed publicly.
            $table->string('moderation_note', 500)->nullable();
            $table->timestamps();
            $table->index(['product_id', 'status', 'created_at']);
        });
        $this->addCheck('product_reviews', 'reviews_rating_check', 'rating >= 1 AND rating <= 5');
        $this->addCheck('product_reviews', 'reviews_status_check',
            "status IN ('pending','approved','rejected')");
        $this->addCheck('product_reviews', 'reviews_locale_check', "locale IN ('ar','en')");

        Schema::create('journal_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('name_ar', 190);
            $table->string('name_en', 190)->nullable();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            // active|disabled|draft — public API returns active only.
            $table->string('status', 20)->default('draft');
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });
        $this->addCheck('journal_categories', 'journal_categories_status_check',
            "status IN ('active','disabled','draft')");

        Schema::create('journal_articles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()
                ->constrained('journal_categories')->nullOnDelete();
            $table->string('slug', 200)->unique();
            $table->string('title_ar', 300);
            $table->string('title_en', 300)->nullable();
            $table->text('excerpt_ar')->nullable();
            $table->text('excerpt_en')->nullable();
            $table->longText('body_ar')->nullable();
            $table->longText('body_en')->nullable();
            $table->string('cover_image_url', 2048)->nullable();
            // draft|published|archived — public API returns published
            // only, and a future published_at means scheduled (hidden
            // until its time), never "live" early.
            $table->string('status', 20)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('author_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('seo_title', 300)->nullable();
            $table->text('seo_description')->nullable();
            $table->boolean('featured')->default(false);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['status', 'published_at']);
        });
        $this->addCheck('journal_articles', 'journal_articles_status_check',
            "status IN ('draft','published','archived')");
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_articles');
        Schema::dropIfExists('journal_categories');
        Schema::dropIfExists('product_reviews');
        Schema::dropIfExists('payment_status_history');
        Schema::dropIfExists('payments');
        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->dropColumn('name_en');
        });
        // Dropping the columns removes their CHECK constraints with them
        // on MySQL/PostgreSQL.
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['payment_method', 'delivery_method']);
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
