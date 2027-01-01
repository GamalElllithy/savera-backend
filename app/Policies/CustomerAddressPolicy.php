<?php

namespace App\Policies;

use App\Models\CustomerAddress;
use App\Models\User;

/**
 * Owner-only addresses. Controllers also scope queries to the owner and
 * answer 404 (not 403) for someone else's address, matching the order
 * endpoint's no-existence-leak rule; this policy is the second gate and
 * the contract for any future admin/customer surface.
 */
class CustomerAddressPolicy
{
    public function viewAny(User $user): bool
    {
        return true; // any signed-in customer, own rows only (query-scoped)
    }

    public function view(User $user, CustomerAddress $address): bool
    {
        return $address->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, CustomerAddress $address): bool
    {
        return $address->user_id === $user->id;
    }

    public function delete(User $user, CustomerAddress $address): bool
    {
        return $address->user_id === $user->id;
    }
}
