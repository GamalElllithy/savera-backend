<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Phase 02 tables. Created empty; NO seeded rates. Shipping stays
        // "to be confirmed" until the client supplies the table (spec §4.10).
        Schema::create('shipping_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name_ar', 190);
            $table->json('governorates')->nullable();
            $table->string('status', 20)->default('disabled');
            $table->timestamps();
        });

        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->constrained('shipping_zones')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->decimal('free_over_amount', 12, 2)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
        });

        // Payment-event intake structure only (Phase 01). No real gateway.
        Schema::create('payment_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 40);
            $table->string('provider_event_id', 190);
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->string('event_type', 60);
            $table->boolean('signature_valid')->default(false);
            $table->char('payload_hash', 64); // hash only, never raw payload/secrets
            $table->timestamp('processed_at')->nullable();
            $table->string('result', 40)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->unique(['provider', 'provider_event_id']); // replay guard, AC-PAY-03
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 120)->primary();
            $table->json('value')->nullable();
            $table->boolean('is_missing_client_input')->default(false);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->string('subject_type', 190)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before')->nullable(); // redacted: no passwords/keys
            $table->json('after')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('payment_events');
        Schema::dropIfExists('shipping_rates');
        Schema::dropIfExists('shipping_zones');
    }
};
