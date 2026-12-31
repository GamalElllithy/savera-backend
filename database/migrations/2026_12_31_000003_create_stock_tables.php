<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // orders is created in migration 000006; order_id FKs are added there
        // to keep creation order portable.
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->integer('delta');
            // order_confirmed|reservation_released|manual_adjustment|return|correction
            $table->string('reason', 40);
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamp('created_at')->nullable();
            // Append-only audit: no updated_at, corrections are new rows.
        });

        Schema::create('stock_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->unsignedBigInteger('cart_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->integer('quantity');
            $table->string('status', 20)->default('active'); // active|converted|released|expired
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['variant_id', 'status', 'expires_at']);
        });

        $this->addCheck('stock_movements', 'movements_reason_check',
            "reason IN ('order_confirmed','reservation_released','manual_adjustment','return','correction')");
        $this->addCheck('stock_reservations', 'reservations_status_check',
            "status IN ('active','converted','released','expired')");
        $this->addCheck('stock_reservations', 'reservations_qty_check', 'quantity > 0');
        $this->addCheck('stock_reservations', 'reservations_owner_check',
            'cart_id IS NOT NULL OR order_id IS NOT NULL');

        $this->protectStockMovements();
    }

    public function down(): void
    {
        $this->unprotectStockMovements();
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('stock_movements');
    }

    /**
     * DB-level append-only protection for stock_movements (spec §4.4).
     * Preferred production control is also revoking UPDATE/DELETE from the
     * application DB account — see database/sql/stock_movements_permissions.sql.example.
     * MARKER (not verified): triggers below are written per driver but have
     * not been executed in this environment (no PHP/database here).
     */
    private function protectStockMovements(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement("CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements
                BEGIN SELECT RAISE(ABORT, 'stock_movements is append-only'); END");
            DB::statement("CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements
                BEGIN SELECT RAISE(ABORT, 'stock_movements is append-only'); END");
        } elseif ($driver === 'mysql') {
            DB::statement("CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements is append-only'");
            DB::statement("CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements
                FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'stock_movements is append-only'");
        } elseif ($driver === 'pgsql') {
            DB::statement("CREATE OR REPLACE FUNCTION savera_stock_movements_append_only() RETURNS trigger AS \$\$
                BEGIN RAISE EXCEPTION 'stock_movements is append-only'; END; \$\$ LANGUAGE plpgsql");
            DB::statement('CREATE TRIGGER stock_movements_no_update BEFORE UPDATE ON stock_movements
                FOR EACH ROW EXECUTE FUNCTION savera_stock_movements_append_only()');
            DB::statement('CREATE TRIGGER stock_movements_no_delete BEFORE DELETE ON stock_movements
                FOR EACH ROW EXECUTE FUNCTION savera_stock_movements_append_only()');
        }
    }

    private function unprotectStockMovements(): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['sqlite', 'mysql'], true)) {
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_no_update');
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_no_delete');
        } elseif ($driver === 'pgsql') {
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_no_update ON stock_movements');
            DB::statement('DROP TRIGGER IF EXISTS stock_movements_no_delete ON stock_movements');
            DB::statement('DROP FUNCTION IF EXISTS savera_stock_movements_append_only()');
        }
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
