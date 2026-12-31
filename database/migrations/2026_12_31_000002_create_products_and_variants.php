<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 160)->unique();
            $table->string('name_ar', 190);
            $table->string('name_en', 190)->nullable();
            $table->text('description_ar')->nullable();
            $table->text('description_en')->nullable();
            $table->string('status', 20)->default('draft'); // active|disabled|draft
            $table->string('seo_title', 255)->nullable();
            $table->string('seo_description', 255)->nullable();
            // Nullable until real product photography exists; never a stock
            // image presented as the product. OG needs 1200x630 (AC-SEO-02).
            $table->string('image_url', 2048)->nullable();
            $table->string('og_image_url', 2048)->nullable();
            $table->integer('sort_order')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('sku', 64)->unique();
            $table->string('label_ar', 120);
            $table->string('label_en', 120)->nullable();
            $table->integer('size_ml')->nullable();
            // Price comes from admin/settings only. No default, no constant
            // in code: the current displayed 50ML price is an unconfirmed
            // estimate and must never be baked in (spec §0.3).
            $table->decimal('price', 12, 2);
            $table->char('currency', 3)->default('EGP');
            $table->integer('stock_quantity')->default(0);
            $table->integer('low_stock_threshold')->nullable();
            $table->string('status', 20)->default('active'); // active|disabled
            $table->softDeletes();
            $table->timestamps();
            $table->index(['product_id', 'status']);
        });

        $this->addCheck('products', 'products_status_check', "status IN ('active','disabled','draft')");
        $this->addCheck('product_variants', 'variants_status_check', "status IN ('active','disabled')");
        $this->addCheck('product_variants', 'variants_price_check', 'price >= 0');
        $this->addCheck('product_variants', 'variants_stock_check', 'stock_quantity >= 0');
        $this->addCheck('product_variants', 'variants_size_check', 'size_ml IS NULL OR size_ml > 0');
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
    }

    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
        // MARKER (not verified): SQLite skips CHECK ALTERs; see README.
    }
};
