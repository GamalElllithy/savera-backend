<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carts', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            // Hash of the guest token, never the token itself.
            $table->char('guest_token_hash', 64)->nullable()->unique();
            $table->string('status', 20)->default('active'); // active|merged|converted|abandoned
            $table->foreignId('merged_into_cart_id')->nullable()->constrained('carts')->nullOnDelete();
            // Applied coupon code (re-evaluated on every cart change, AC-COUP-03).
            $table->string('coupon_code', 64)->nullable();
            // NOT NULL for guest carts (enforced in CartService; duration from
            // the guest_cart_ttl_days setting — production value still missing).
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        Schema::create('cart_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->integer('quantity');
            // For price-change notices only; never used in any calculation.
            $table->decimal('price_at_add', 12, 2);
            $table->timestamps();
            $table->unique(['cart_id', 'variant_id']); // AC-CART-03: no duplicate variant rows
        });

        $this->addCheck('carts', 'carts_status_check', "status IN ('active','merged','converted','abandoned')");
        $this->addCheck('cart_items', 'cart_items_qty_check', 'quantity > 0');

        // One active cart per user, where the engine supports partial indexes.
        // MARKER (not verified): MySQL has no partial unique index; there the
        // rule is enforced inside a transaction in CartService.
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement("CREATE UNIQUE INDEX carts_one_active_per_user ON carts (user_id)
                WHERE status = 'active' AND user_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
