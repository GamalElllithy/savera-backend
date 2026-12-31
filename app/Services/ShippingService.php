<?php

namespace App\Services;

use App\Models\ShippingRate;

/**
 * Shipping is unknown until the client supplies governorate rates
 * (spec §4.10, §10 item 3). Tables ship empty, so this returns null and the
 * customer sees "to be confirmed" — never an invented number, never zero
 * as a stand-in for unknown (AC-PAY-05). Phase 02 fills the tables.
 */
class ShippingService
{
    public const UNKNOWN_TEXT = 'يتحدد بعد التأكيد';
    public const GRAND_TOTAL_NOT_FINAL_TEXT = 'الإجمالي لا يشمل الشحن، والشحن يتحدد بعد التأكيد، والمبلغ ليس نهائيًا';

    /** @return array{amount:?string,status:string,text:?string} */
    public function quote(?string $governorate, string $netAfterDiscounts): array
    {
        if ($governorate !== null && $governorate !== '') {
            $rate = ShippingRate::query()
                ->whereHas('zone', fn ($q) => $q->where('status', 'active'))
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->with('zone')
                ->get()
                ->first(fn (ShippingRate $r) => in_array($governorate, $r->zone->governorates ?? [], true));

            if ($rate !== null) {
                if ($rate->free_over_amount !== null
                    && Money::compare($netAfterDiscounts, (string) $rate->free_over_amount) >= 0) {
                    return ['amount' => '0.00', 'status' => 'free_confirmed', 'text' => null];
                }

                return ['amount' => Money::normalize((string) $rate->amount), 'status' => 'quoted', 'text' => null];
            }
        }

        return ['amount' => null, 'status' => 'pending_confirmation', 'text' => self::UNKNOWN_TEXT];
    }
}
