<?php

namespace App\Services;

use App\Models\CustomerAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Default-address invariant (PHASE 05): while a customer has any address,
 * exactly one is_default. All writes run in a transaction that locks the
 * user row, serialising concurrent address mutations for that customer
 * (MySQL/PostgreSQL; SQLite serialises writes anyway — see README caveat).
 */
class CustomerAddressService
{
    public function create(User $user, array $attributes): CustomerAddress
    {
        return DB::transaction(function () use ($user, $attributes) {
            $this->lockUser($user);
            $hasAny = CustomerAddress::query()->where('user_id', $user->id)->exists();
            $makeDefault = ! $hasAny || ! empty($attributes['is_default']);

            if ($makeDefault) {
                $this->clearDefaults($user);
            }

            return CustomerAddress::query()->create(array_merge($attributes, [
                'user_id' => $user->id,
                'is_default' => $makeDefault,
            ]));
        });
    }

    public function update(CustomerAddress $address, array $attributes): CustomerAddress
    {
        return DB::transaction(function () use ($address, $attributes) {
            $user = $address->user;
            $this->lockUser($user);

            if (array_key_exists('is_default', $attributes)) {
                if ($attributes['is_default']) {
                    $this->clearDefaults($user, exceptId: $address->id);
                } elseif ($address->is_default) {
                    // Unsetting the only default would break the invariant:
                    // promote the oldest other address, or keep this one
                    // default when it is the customer's sole address.
                    $replacement = CustomerAddress::query()
                        ->where('user_id', $user->id)
                        ->whereKeyNot($address->id)
                        ->orderBy('created_at')->orderBy('id')
                        ->first();
                    if ($replacement !== null) {
                        $replacement->update(['is_default' => true]);
                    } else {
                        $attributes['is_default'] = true;
                    }
                }
            }

            $address->update($attributes);

            return $address->fresh();
        });
    }

    public function makeDefault(CustomerAddress $address): CustomerAddress
    {
        return $this->update($address, ['is_default' => true]);
    }

    public function delete(CustomerAddress $address): void
    {
        DB::transaction(function () use ($address) {
            $user = $address->user;
            $this->lockUser($user);
            $wasDefault = $address->is_default;
            $address->delete(); // soft delete

            if ($wasDefault) {
                $replacement = CustomerAddress::query()
                    ->where('user_id', $user->id)
                    ->orderBy('created_at')->orderBy('id')
                    ->first();
                $replacement?->update(['is_default' => true]);
            }
        });
    }

    private function clearDefaults(User $user, ?int $exceptId = null): void
    {
        CustomerAddress::query()
            ->where('user_id', $user->id)
            ->where('is_default', true)
            ->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))
            ->update(['is_default' => false]);
    }

    private function lockUser(User $user): void
    {
        User::query()->whereKey($user->id)->lockForUpdate()->first();
    }
}
