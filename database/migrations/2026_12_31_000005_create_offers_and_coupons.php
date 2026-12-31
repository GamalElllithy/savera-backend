<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offers', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name_ar', 190);
            $table->string('name_en', 190)->nullable();
            // bundle_fixed_price|second_half_price|buy_x_get_y_free|percentage|fixed_amount
            $table->string('type', 40);
            // Type parameters from admin only. Money inside JSON is a decimal
            // string, e.g. {"variant_id":1,"quantity":4,"bundle_price":"1000.00"}.
            $table->json('config');
            // Unique among active conflicting offers (spec §5.3). Enforced in
            // OfferService + the savera:validate-offers boot check, because
            // "conflicting" depends on eligible variants, not just the number.
            $table->integer('priority');
            $table->boolean('stackable')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->string('status', 20)->default('disabled'); // active|disabled
            $table->timestamps();
            $table->index(['status', 'priority']);
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique(); // stored uppercase, compared case-insensitively
            $table->string('type', 20); // percentage|fixed_amount
            $table->decimal('value', 12, 2);
            $table->decimal('min_subtotal', 12, 2)->nullable();
            $table->decimal('max_discount', 12, 2)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->integer('usage_limit')->nullable();
            $table->integer('usage_count')->default(0);
            $table->integer('per_customer_limit')->nullable();
            $table->boolean('stackable_with_coupons')->default(false);
            $table->string('status', 20)->default('active'); // active|disabled
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('coupon_redemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('coupon_id')->constrained('coupons')->restrictOnDelete();
            $table->unsignedBigInteger('order_id')->index(); // FK added in 000006
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // SHA-256 of the E.164-normalised phone; never the raw number.
            $table->char('customer_phone_hash', 64)->nullable();
            $table->decimal('discount_amount', 12, 2);
            $table->timestamp('created_at')->nullable();
            $table->unique(['coupon_id', 'order_id']);
            // Guest per-customer coupon limit looks up by phone hash here
            // (never users.phone, which no query searches). Plain index on
            // every driver incl. MySQL; the partial UNIQUE below adds the
            // once-only guard where the driver supports it.
            $table->index(['coupon_id', 'customer_phone_hash']);
        });

        $this->addCheck('offers', 'offers_type_check',
            "type IN ('bundle_fixed_price','second_half_price','buy_x_get_y_free','percentage','fixed_amount')");
        $this->addCheck('offers', 'offers_status_check', "status IN ('active','disabled')");
        $this->addCheck('offers', 'offers_window_check', 'ends_at IS NULL OR starts_at IS NULL OR ends_at > starts_at');
        $this->addCheck('coupons', 'coupons_type_check', "type IN ('percentage','fixed_amount')");
        $this->addCheck('coupons', 'coupons_status_check', "status IN ('active','disabled')");
        $this->addCheck('coupons', 'coupons_value_check', 'value > 0');
        $this->addCheck('coupons', 'coupons_usage_check', 'usage_count >= 0');

        // Per-customer once-only guards that hold even under concurrency.
        // MARKER (not verified): partial indexes need PostgreSQL/SQLite; on
        // MySQL the same rule is enforced under the coupon row lock at
        // checkout (spec §4.8) and must be re-verified there.
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX coupon_redemptions_once_per_user
                ON coupon_redemptions (coupon_id, user_id) WHERE user_id IS NOT NULL');
            DB::statement('CREATE UNIQUE INDEX coupon_redemptions_once_per_phone
                ON coupon_redemptions (coupon_id, customer_phone_hash) WHERE customer_phone_hash IS NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupons');
        Schema::dropIfExists('offers');
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
