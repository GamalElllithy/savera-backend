<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // customer|staff|admin — role column + Policies, no permissions
            // package until its licence/version check passes (spec §1.1, §0.6).
            $table->string('role', 20)->default('customer');
            $table->string('phone', 30)->nullable();
        });

        $this->addCheck('users', 'users_role_check', "role IN ('customer','staff','admin')");
    }

    public function down(): void
    {
        // Drop the CHECK first: MySQL 8 refuses to drop a column a CHECK
        // references (error 3959). SQLite never added the constraint;
        // Postgres would drop it with the column, explicit is harmless.
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE users DROP CHECK users_role_check');
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE users DROP CONSTRAINT users_role_check');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'phone']);
        });
    }

    /**
     * CHECK constraints via raw SQL on MySQL/PostgreSQL.
     * MARKER (not verified): SQLite skips the ALTER form; application-level
     * validation enforces the same sets there. Re-verify on MySQL 8/Postgres.
     */
    private function addCheck(string $table, string $name, string $expression): void
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'pgsql'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
