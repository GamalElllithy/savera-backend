<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * One email identity rule for every account surface (register, login,
 * profile email change, forgot/reset, admin create, console create):
 * trim + lowercase, stored normalized, compared normalized. Without
 * this, "A@x.test" and "a@x.test" are two accounts on PostgreSQL/SQLite
 * (case-sensitive unique) and one account on MySQL ci collations —
 * behaviour must not depend on the host database collation. Migration
 * 000014 adds a functional unique index on LOWER(email) as the
 * database-level backstop for legacy mixed-case rows.
 */
final class AccountEmail
{
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /**
     * Uniqueness check on the normalized form, including legacy rows
     * that were stored mixed-case before this slice. Throws the same
     * validation shape the `unique:users,email` rule produces, so the
     * frontend handles one error form.
     */
    public static function assertAvailable(string $normalizedEmail, ?int $ignoreUserId = null): void
    {
        $exists = User::query()
            ->whereRaw('LOWER(email) = ?', [$normalizedEmail])
            ->when($ignoreUserId !== null, fn ($q) => $q->whereKeyNot($ignoreUserId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'email' => ['البريد الإلكتروني ده مسجل قبل كده.'],
            ]);
        }
    }
}
