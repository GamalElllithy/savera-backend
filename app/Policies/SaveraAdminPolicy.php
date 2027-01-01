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

    /** Payment status changes (mark paid/refunded/...) are admin-only. */
    public function managePayments(User $user): bool
    {
        return $user->isAdmin();
    }

    /** Shipping zones/rates and pickup settings are money: admin-only. */
    public function manageShipping(User $user): bool
    {
        return $user->isAdmin();
    }

    /** Review moderation is admin-only; staff may view the queue. */
    public function moderateReviews(User $user): bool
    {
        return $user->isAdmin();
    }

    /** Journal publishing is editorial: admin-only writes. */
    public function manageJournal(User $user): bool
    {
        return $user->isAdmin();
    }

    /** World publishing is editorial: admin-only writes (Brand seq 901). */
    public function manageWorlds(User $user): bool
    {
        return $user->isAdmin();
    }

    public function delete(User $user): bool
    {
        return $user->isAdmin();
    }

    /**
     * Account management (list/create staff+admin/disable/reactivate/
     * role/reset-trigger) is admin-only: staff never decide who holds
     * an account or with what role.
     */
    public function manageAccounts(User $user): bool
    {
        return $user->isAdmin();
    }
}
