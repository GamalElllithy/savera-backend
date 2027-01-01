<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WishlistItem;

/** Owner-only wishlist; same 404-not-403 controller rule as addresses. */
class WishlistItemPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, WishlistItem $item): bool
    {
        return $item->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function delete(User $user, WishlistItem $item): bool
    {
        return $item->user_id === $user->id;
    }
}
