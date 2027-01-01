<?php

namespace App\Models\Concerns;

/**
 * Add to the host app's App\Models\User:
 *   use HasSaveraRole;
 * and add 'role' and 'phone' to $fillable. Roles: customer|staff|admin.
 * Accounts slice: `disabled_at` (migration 000014) is the deactivation
 * state — null = active. Do NOT add 'role'/'disabled_at' handling to
 * customer-facing mass assignment; AccountService force-fills them.
 */
trait HasSaveraRole
{
    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isStaff(): bool
    {
        return $this->role === 'staff';
    }

    public function isCustomer(): bool
    {
        return ($this->role ?? 'customer') === 'customer';
    }

    public function isDisabled(): bool
    {
        return ($this->disabled_at ?? null) !== null;
    }
}
