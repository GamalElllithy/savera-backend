<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checkout-wiring slice: scope payments.idempotency_key by provider.
 *
 * Migration 000012 made the key globally unique. That is the wrong
 * namespace: each provider/client integration generates idempotency
 * keys independently, so the same key string arriving under a
 * different provider is a different key and must not collide (or 409)
 * against an unrelated provider's payment. The correct scope is
 * (provider, idempotency_key) — the same scoping this schema already
 * uses for payments.provider_reference (000012) and
 * payment_events (provider, provider_event_id) (000007).
 *
 * Deliberately NOT (order_id, provider, idempotency_key): within one
 * provider, reusing a key for a different order is a different payload
 * and PaymentService must keep answering 409 IDEMPOTENCY_KEY_REUSED.
 * Order-scoping would silently allow that reuse and lose the conflict
 * signal. Same provider + same key + same order/method still returns
 * the original payment.
 *
 * Existing rows already satisfy the global unique, so they satisfy the
 * composite one; no data is rewritten, merged, or deleted. NULL keys
 * (intents created without a key) do not collide in a unique index on
 * MySQL/PostgreSQL/SQLite.
 *
 * down() restores the global unique and therefore fails loudly if the
 * same key has meanwhile been used under two providers. That failure
 * is the correct signal, not something to paper over by deleting
 * payment rows: an operator must resolve those payments by hand before
 * rolling back past this migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->unique(['provider', 'idempotency_key'], 'payments_provider_idempotency_unique');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique('payments_provider_idempotency_unique');
            $table->unique('idempotency_key');
        });
    }
};
