<?php

namespace App\Models\Concerns;

/**
 * Add to the host app's App\Models\User:
 *   use HasSaveraRole;
 * and add 'role' and 'phone' to $fillable. Roles: customer|staff|admin.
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
}
