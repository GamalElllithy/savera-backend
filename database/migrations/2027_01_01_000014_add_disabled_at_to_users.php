<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Accounts slice: account status + email-identity backstop.
 *
 * `disabled_at` is the single source of truth for deactivation (null =
 * active). A timestamp, not a boolean, so "when was this account
 * disabled" is answerable from the row itself; who/why lives in
 * audit_logs (account.disabled). Disabled accounts cannot log in, and
 * RequireAccountAuthentication ends a live session on its next request.
 *
 * The functional unique index on LOWER(email) makes email uniqueness
 * case-insensitive on every driver (MySQL ci collations already were;
 * PostgreSQL/SQLite were not). Application code stores emails
 * normalized (AccountEmail) from this slice on; the index guards legacy
 * mixed-case rows. If the host already holds two rows that differ only
 * by email case, creating the index FAILS LOUDLY — resolve those rows
 * by hand (merge/rename) and re-run; this migration never merges or
 * deletes accounts silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('disabled_at')->nullable()->after('phone');
            $table->index('disabled_at', 'users_disabled_at_index');
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            // MySQL 8 functional index syntax needs the extra parentheses.
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users ((LOWER(email)))');
        } elseif (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (LOWER(email))');
        }
        // Other drivers: application-level normalization + the existing
        // unique(email) still apply; MARKER (not verified) for exotic hosts.
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement('DROP INDEX users_email_lower_unique ON users');
        } elseif (in_array($driver, ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS users_email_lower_unique');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_disabled_at_index');
            $table->dropColumn('disabled_at');
        });
    }
};
