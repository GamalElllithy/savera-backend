<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 36)->unique();
            $table->string('order_number', 32)->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('customer_name', 190);
            $table->string('customer_phone', 30);
            $table->string('customer_email', 190)->nullable();
            $table->text('address_text')->nullable();
            $table->string('governorate', 120)->nullable();
            // pending_confirmation|confirmed|preparing|shipped|delivered|cancelled
            $table->string('status', 30)->default('pending_confirmation');
            // unpaid|pending|paid|failed|refunded — paid only via signed
            // callback or a documented admin action (spec §4.9).
            $table->string('payment_status', 30)->default('unpaid');
            $table->decimal('subtotal', 12, 2);
            $table->decimal('discount_total', 12, 2)->default(0);
            // Historical fact at confirm time; never recomputed later.
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->string('tax_mode', 20); // inclusive|exclusive — NOT NULL for confirmed orders
            $table->decimal('tax_rate_snapshot', 6, 4);
            // NULL = unknown. Zero is never a substitute for unknown (AC-PAY-05).
            $table->decimal('shipping_amount', 12, 2)->nullable();
            $table->string('shipping_status', 30)->default('pending_confirmation');
            // NULL while shipping is unknown; the API pairs it with explicit
            // "not final" text and grand_total_is_final=false.
            $table->decimal('grand_total', 12, 2)->nullable();
            $table->char('currency', 3)->default('EGP');
            $table->string('idempotency_key', 128)->unique();
            // Consent evidence (spec §10 item 11): NOT NULL for customer orders.
            $table->string('consent_text_version', 64);
            $table->timestamp('consented_at');
            $table->timestamp('placed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'placed_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->string('product_name_snapshot', 190);
            $table->string('variant_label_snapshot', 120);
            $table->string('sku_snapshot', 64);
            $table->decimal('unit_price', 12, 2);
            $table->integer('quantity');
            $table->decimal('line_subtotal', 12, 2);
            $table->decimal('line_discount', 12, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('line_total', 12, 2);
            $table->timestamps();
        });

        Schema::create('order_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('kind', 20); // offer|coupon|manual
            $table->foreignId('offer_id')->nullable()->constrained('offers')->nullOnDelete();
            $table->foreignId('coupon_id')->nullable()->constrained('coupons')->nullOnDelete();
            $table->string('label_snapshot', 190);
            $table->decimal('amount', 12, 2); // discount value, >= 0
            $table->json('details')->nullable();
            $table->timestamps();
        });

        // MySQL 8 error 3823: a column used in a CHECK constraint cannot
        // also be used in a foreign key with a referential action
        // (cart_id CASCADE / order_id SET NULL below). On MySQL only, drop
        // the owner CHECK from migration 000003 before adding those FKs
        // and enforce the identical rule with BEFORE INSERT/UPDATE
        // triggers instead (see below). PostgreSQL keeps the CHECK;
        // SQLite never added it. No test or rule is weakened: a
        // reservation still requires cart_id or order_id.
        if (DB::connection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE stock_reservations DROP CHECK reservations_owner_check');
        }

        // Deferred FKs from earlier migrations.
        Schema::table('stock_movements', function (Blueprint $table) {
            // restrictOnDelete, not SET NULL: stock_movements is
            // append-only, and cascaded FK actions do not fire triggers
            // in MySQL, so SET NULL would silently rewrite a movement
            // row and sever its order link (PostgreSQL raises instead).
            // An order with stock movements therefore cannot be
            // deleted on any driver; write a correction movement.
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
        });
        Schema::table('stock_reservations', function (Blueprint $table) {
            $table->foreign('cart_id')->references('id')->on('carts')->cascadeOnDelete();
            // restrictOnDelete, not SET NULL: cascaded FK actions do not
            // fire triggers in MySQL, so SET NULL could leave an
            // order-only reservation ownerless without the owner
            // triggers above ever running. An existing reservation
            // therefore blocks order deletion on every driver; code
            // deleting an order must handle its reservations first.
            // (Cart deletion cascades the reservation away, so it
            // cannot orphan one.)
            $table->foreign('order_id')->references('id')->on('orders')->restrictOnDelete();
        });
        Schema::table('coupon_redemptions', function (Blueprint $table) {
            $table->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete();
        });

        if (DB::connection()->getDriverName() === 'mysql') {
            // Replacement for reservations_owner_check (dropped above):
            // same predicate, enforced on every direct insert/update.
            DB::statement("CREATE TRIGGER stock_reservations_owner_insert
                BEFORE INSERT ON stock_reservations FOR EACH ROW
                BEGIN
                    IF NEW.cart_id IS NULL AND NEW.order_id IS NULL THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'stock_reservations requires cart_id or order_id';
                    END IF;
                END");
            DB::statement("CREATE TRIGGER stock_reservations_owner_update
                BEFORE UPDATE ON stock_reservations FOR EACH ROW
                BEGIN
                    IF NEW.cart_id IS NULL AND NEW.order_id IS NULL THEN
                        SIGNAL SQLSTATE '45000'
                            SET MESSAGE_TEXT = 'stock_reservations requires cart_id or order_id';
                    END IF;
                END");
        }

        $this->addCheck('orders', 'orders_status_check',
            "status IN ('pending_confirmation','confirmed','preparing','shipped','delivered','cancelled')");
        $this->addCheck('orders', 'orders_payment_status_check',
            "payment_status IN ('unpaid','pending','paid','failed','refunded')");
        $this->addCheck('orders', 'orders_discount_check',
            'discount_total >= 0 AND discount_total <= subtotal');
        $this->addCheck('orders', 'orders_tax_mode_check', "tax_mode IN ('inclusive','exclusive')");
        $this->addCheck('orders', 'orders_shipping_status_check',
            "shipping_status IN ('pending_confirmation','quoted','free_confirmed')");
        $this->addCheck('order_items', 'order_items_qty_check', 'quantity > 0');
        $this->addCheck('order_items', 'order_items_discount_check', 'line_discount <= line_subtotal');
        $this->addCheck('order_adjustments', 'adjustments_kind_check', "kind IN ('offer','coupon','manual')");
        $this->addCheck('order_adjustments', 'adjustments_amount_check', 'amount >= 0');
    }

    public function down(): void
    {
        $isMysql = DB::connection()->getDriverName() === 'mysql';
        if ($isMysql) {
            DB::statement('DROP TRIGGER IF EXISTS stock_reservations_owner_insert');
            DB::statement('DROP TRIGGER IF EXISTS stock_reservations_owner_update');
        }
        Schema::table('coupon_redemptions', fn (Blueprint $t) => $t->dropForeign(['order_id']));
        Schema::table('stock_reservations', function (Blueprint $t) {
            $t->dropForeign(['cart_id']);
            $t->dropForeign(['order_id']);
        });
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropForeign(['order_id']));
        if ($isMysql) {
            // Restore the CHECK dropped in up(), now that the FKs with
            // referential actions are gone. Fails loudly if ownerless
            // reservation rows exist, rather than silently dropping the rule.
            DB::statement('ALTER TABLE stock_reservations ADD CONSTRAINT reservations_owner_check '
                .'CHECK (cart_id IS NOT NULL OR order_id IS NOT NULL)');
        }
        Schema::dropIfExists('order_adjustments');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
