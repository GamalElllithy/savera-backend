<?php

namespace App\Policies;

use App\Models\User;

/**
 * Admin/staff split (spec §7): admin everything; staff orders + stock +
 * product viewing, never prices/offers/settings, never deletes.
 * Register per-resource in the host app or check these methods in Filament
 * resources (canCreate/canEdit/canDelete overrides call into here).
 */
class SaveraAdminPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isAdmin() || $user->isStaff();
    }

    public function manageOrders(User $user): bool
    {
        return $user->isAdmin() || $user->isStaff();
    }

    public function adjustStock(User $user): bool
    {
        return $user->isAdmin() || $user->isStaff();
    }

    public function changePrices(User $user): bool
    {
        return $user->isAdmin();
    }

    public function manageOffersAndCoupons(User $user): bool
    {
        return $user->isAdmin();
    }

    public function manageSettings(User $user): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user): bool
    {
        return $user->isAdmin();
    }
}
