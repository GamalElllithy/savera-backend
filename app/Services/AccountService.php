<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

/**
 * Customer/admin account operations (accounts slice). Controllers own
 * HTTP validation shape; this service owns the invariants that must not
 * drift between surfaces:
 *  - email identity is normalized everywhere (AccountEmail);
 *  - role/disabled state can never be set from customer input — only
 *    the admin methods below change them, always audited;
 *  - the last active admin can never be disabled or demoted;
 *  - no credential is ever returned, logged, or audited (AuditLogger
 *    also redacts password/token keys as a backstop).
 */
final class AccountService
{
    /**
     * Password policy for every password SET (register, change, reset,
     * console create-admin). Spec §7 asks for strong passwords (admin
     * surface); the same floor applies to customers so there is one
     * rule to communicate. Existing weaker passwords keep working for
     * login — the policy bites only when a password is set. No
     * uncompromised() check: that calls an external API (network +
     * third-party disclosure of a hash prefix) and needs a host/client
     * decision first.
     */
    public static function passwordRule(): PasswordRule
    {
        return PasswordRule::min(10)->letters()->numbers();
    }

    /** Public account shape. Additive over the pre-slice presenter. */
    public static function present(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role ?? 'customer',
            // Honest verification state: null until a verification flow
            // exists (none ships in this slice — open decision). Never
            // synthesize a verified timestamp.
            'email_verified_at' => self::iso($user->email_verified_at),
            'disabled_at' => self::iso($user->disabled_at),
        ];
    }

    /**
     * ISO-8601 for a timestamp attribute that may be Carbon (cast on
     * the host User model) or a plain string (no cast declared for
     * disabled_at — the host model is not ours to edit). Never assume.
     */
    private static function iso(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $value instanceof \DateTimeInterface
            ? $value->format(DATE_ATOM)
            : (string) $value;
    }

    /**
     * Update own profile. Allowlist only: name, phone, and email (with
     * current-password confirmation). role / disabled_at /
     * email_verified_at in client input are ignored by construction —
     * this method never reads them.
     */
    public function updateProfile(User $user, array $validated): User
    {
        $before = ['name' => $user->name, 'phone' => $user->phone, 'email' => $user->email];
        $emailChanged = false;

        if (array_key_exists('name', $validated)) {
            $user->name = trim((string) $validated['name']);
        }
        if (array_key_exists('phone', $validated)) {
            $user->phone = self::normalizePhone($validated['phone']);
        }
        if (array_key_exists('email', $validated) && $validated['email'] !== null) {
            $newEmail = AccountEmail::normalize((string) $validated['email']);
            if ($newEmail !== AccountEmail::normalize((string) $user->email)) {
                $current = (string) ($validated['current_password'] ?? '');
                if ($current === '' || ! Hash::check($current, (string) $user->password)) {
                    throw ValidationException::withMessages([
                        'current_password' => ['كلمة السر الحالية مطلوبة عشان تغيّر البريد الإلكتروني.'],
                    ]);
                }
                AccountEmail::assertAvailable($newEmail, $user->id);
                $user->email = $newEmail;
                // The new address is unverified until a verification flow
                // exists; carrying the old timestamp over would be a lie.
                $user->email_verified_at = null;
                $emailChanged = true;
            }
        }

        $user->save();

        if ($emailChanged) {
            AuditLogger::log($user->id, 'account.email_changed', $user,
                ['email' => $before['email']], ['email' => $user->email]);
        }

        return $user;
    }

    /** Normalize a profile/register phone to E.164, or null when cleared. */
    public static function normalizePhone(mixed $raw): ?string
    {
        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }
        $e164 = PhoneNormalizer::toE164((string) $raw);
        if (! preg_match('/^\+[0-9]{8,15}$/', $e164)) {
            throw ValidationException::withMessages([
                'phone' => ['رقم الهاتف مش صحيح.'],
            ]);
        }

        return $e164;
    }

    /**
     * Change own password (current password required by the caller
     * validation + re-checked here). Rotates remember_token so remember
     * cookies die, and deletes other database sessions when the host
     * uses the database session driver. With file/cookie/array drivers
     * other sessions cannot be enumerated from here — documented in
     * docs/accounts-api.md, not papered over. The caller regenerates
     * the current session id.
     */
    public function changePassword(User $user, string $currentPassword, string $newPassword, ?string $currentSessionId): void
    {
        if (! Hash::check($currentPassword, (string) $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['كلمة السر الحالية مش صح.'],
            ]);
        }

        $user->forceFill([
            'password' => Hash::make($newPassword),
            'remember_token' => Str::random(60),
        ])->save();

        self::deleteOtherSessions($user, $currentSessionId);
        AuditLogger::log($user->id, 'account.password_changed', $user, null, null);
    }

    /**
     * Delete the user's sessions (all, or all except $keepSessionId)
     * when — and only when — the host stores sessions in the database.
     * Returns how many rows were deleted (0 when not applicable).
     */
    public static function deleteOtherSessions(User $user, ?string $keepSessionId = null): int
    {
        if (config('session.driver') !== 'database' || ! Schema::hasTable('sessions')) {
            return 0;
        }

        return DB::table('sessions')
            ->where('user_id', $user->id)
            ->when($keepSessionId !== null, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();
    }

    // -----------------------------------------------------------------
    // Admin account management. Every method assumes the caller already
    // passed SaveraAdminPolicy::manageAccounts (admin only); the guards
    // here are the invariants, not the authorization.
    // -----------------------------------------------------------------

    /**
     * Create a staff/admin account by invitation: the admin never
     * chooses or sees a password. The account starts with an
     * unguessable random password hash and the invitee sets their own
     * via the password-reset broker link. If mail is not configured on
     * the host the link simply does not arrive — `reset_link_sent`
     * reports the broker status honestly and the admin can re-trigger
     * (sendPasswordReset) once mail works. No default credential exists
     * at any point.
     *
     * @return array{user: User, reset_link_sent: bool}
     */
    public function createManagedAccount(User $actor, string $name, string $email, string $role): array
    {
        $normalized = AccountEmail::normalize($email);
        AccountEmail::assertAvailable($normalized);

        $user = new User();
        $user->forceFill([
            'name' => trim($name),
            'email' => $normalized,
            'password' => Hash::make(Str::random(64)),
            'role' => $role,
            'disabled_at' => null,
        ])->save();

        AuditLogger::log($actor->id, 'account.created_by_admin', $user, null,
            ['email' => $user->email, 'role' => $role]);

        return ['user' => $user, 'reset_link_sent' => $this->sendResetLink($user)];
    }

    /** Trigger a password-reset link for an account (admin action). */
    public function sendPasswordReset(User $actor, User $target): bool
    {
        $sent = $this->sendResetLink($target);
        AuditLogger::log($actor->id, 'account.password_reset_requested_by_admin', $target,
            null, ['reset_link_sent' => $sent]);

        return $sent;
    }

    private function sendResetLink(User $user): bool
    {
        try {
            return Password::sendResetLink(['email' => $user->email]) === Password::RESET_LINK_SENT;
        } catch (\Throwable) {
            // Mail transport failure is a host configuration problem;
            // report "not sent" instead of 500ing the admin action.
            // Nothing about the token is logged (there is none to log:
            // the broker owns it and it never reaches this code).
            return false;
        }
    }

    public function disableAccount(User $actor, User $target): User
    {
        if ($actor->id === $target->id) {
            throw new SaveraApiException('CANNOT_DISABLE_SELF', 'مش تقدر تعطّل حسابك بنفسك.', 422);
        }
        if ($target->disabled_at !== null) {
            return $target; // idempotent: already disabled, no second audit row
        }

        DB::transaction(function () use ($actor, $target) {
            $this->assertNotLastActiveAdmin($target);
            $target->forceFill([
                'disabled_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();
            AuditLogger::log($actor->id, 'account.disabled', $target,
                ['disabled_at' => null], ['disabled_at' => self::iso($target->disabled_at)]);
        });

        // End live sessions immediately where the driver allows it;
        // otherwise RequireAccountAuthentication ends them on next use.
        self::deleteOtherSessions($target);

        return $target;
    }

    public function reactivateAccount(User $actor, User $target): User
    {
        if ($target->disabled_at === null) {
            return $target; // idempotent
        }
        $before = self::iso($target->disabled_at);
        $target->forceFill(['disabled_at' => null])->save();
        AuditLogger::log($actor->id, 'account.reactivated', $target,
            ['disabled_at' => $before], ['disabled_at' => null]);

        return $target;
    }

    public function changeRole(User $actor, User $target, string $role): User
    {
        if ($actor->id === $target->id) {
            throw new SaveraApiException('CANNOT_CHANGE_OWN_ROLE', 'مش تقدر تغيّر دور حسابك بنفسك.', 422);
        }
        if (($target->role ?? 'customer') === $role) {
            return $target; // idempotent
        }

        DB::transaction(function () use ($actor, $target, $role) {
            if ($role !== 'admin') {
                $this->assertNotLastActiveAdmin($target);
            }
            $before = $target->role ?? 'customer';
            $target->forceFill(['role' => $role])->save();
            AuditLogger::log($actor->id, 'account.role_changed', $target,
                ['role' => $before], ['role' => $role]);
        });

        return $target;
    }

    /**
     * The store must never be left with zero active admins. Locks the
     * active-admin rows inside the caller's transaction so two admins
     * disabling/demoting each other concurrently cannot both pass
     * (row locking is a no-op on SQLite — same standing caveat as
     * AC-STOCK-02; MySQL 8/PostgreSQL enforce it).
     */
    private function assertNotLastActiveAdmin(User $target): void
    {
        if (($target->role ?? 'customer') !== 'admin' || $target->disabled_at !== null) {
            return;
        }
        $activeAdmins = User::query()
            ->where('role', 'admin')->whereNull('disabled_at')
            ->lockForUpdate()->count();
        if ($activeAdmins <= 1) {
            throw new SaveraApiException('LAST_ACTIVE_ADMIN',
                'ده آخر حساب إدارة نشط، مش ممكن تعطيله أو تغيير دوره.', 422);
        }
    }
}
