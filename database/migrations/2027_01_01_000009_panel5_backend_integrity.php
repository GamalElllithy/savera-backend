<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Panel5 backend-integrity fixes (Wally, 2027-01-01):
 *
 * 1. Idempotency keys become owner-scoped. The old global UNIQUE on
 *    orders.idempotency_key let one customer's key return (and disclose)
 *    another customer's order. New shape: idempotency_scope (hash of the
 *    account, or of the guest cart) + idempotency_payload_hash, with the
 *    unique constraint on (scope, key). Existing rows keep scope NULL;
 *    NULLs do not collide in a unique index on MySQL/PostgreSQL/SQLite,
 *    and CheckoutService treats a null payload hash as a legacy retry.
 *    orders.cart_id records which cart converted into the order.
 *
 * 2. The coupon once-per-customer partial unique indexes from migration
 *    000005 are dropped: they hard-code a limit of 1 and break any coupon
 *    whose per_customer_limit is greater than 1 (the second legitimate
 *    redemption died on a unique violation). The limit itself is still
 *    enforced at checkout under the coupon row lock by counting
 *    redemptions (CheckoutService::assertCouponRedeemable), which is the
 *    only mechanism that can express an arbitrary limit on every driver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->char('idempotency_scope', 64)->nullable()->after('idempotency_key');
            $table->char('idempotency_payload_hash', 64)->nullable()->after('idempotency_scope');
            $table->foreignId('cart_id')->nullable()->after('user_id')
                ->constrained('carts')->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->unique(['idempotency_scope', 'idempotency_key'], 'orders_idempotency_scoped_unique');
        });

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS coupon_redemptions_once_per_user');
            DB::statement('DROP INDEX IF EXISTS coupon_redemptions_once_per_phone');
        }
    }

    public function down(): void
    {
        // Recreating the once-per-customer indexes fails loudly if a
        // per_customer_limit > 1 coupon has already been redeemed twice;
        // that is the correct signal, not something to paper over.
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX coupon_redemptions_once_per_user
                ON coupon_redemptions (coupon_id, user_id) WHERE user_id IS NOT NULL');
            DB::statement('CREATE UNIQUE INDEX coupon_redemptions_once_per_phone
                ON coupon_redemptions (coupon_id, customer_phone_hash) WHERE customer_phone_hash IS NOT NULL');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique('orders_idempotency_scoped_unique');
            $table->unique('idempotency_key');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cart_id');
            $table->dropColumn(['idempotency_scope', 'idempotency_payload_hash']);
        });
    }
};
