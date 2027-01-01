<?php

namespace App\Services;

use App\Models\ShippingRate;
use App\Models\ShippingZone;

/**
 * Shipping is unknown until the client supplies governorate rates
 * (spec §4.10, §10 item 3). Tables ship empty, so this returns null and the
 * customer sees "to be confirmed" — never an invented number, never zero
 * as a stand-in for unknown (AC-PAY-05). Phase 02 fills the tables.
 *
 * Commerce slice additions (quote() behaviour is unchanged):
 * - options(): delivery + pickup choices for the storefront, each with
 *   honest availability. Pickup exists only when operations enable it
 *   AND record a label/address; its amount is the recorded
 *   pickup_amount setting or null (unknown) — code never assumes pickup
 *   is free, and never invents a pickup point.
 * - zones(): active zones with their current rate summary for display.
 *   Disabled/draft zones and expired/future rates never appear.
 */
class ShippingService
{
    public const UNKNOWN_TEXT = 'يتحدد بعد التأكيد';
    public const GRAND_TOTAL_NOT_FINAL_TEXT = 'الإجمالي لا يشمل الشحن، والشحن يتحدد بعد التأكيد، والمبلغ ليس نهائيًا';
    // Same honesty for an unrecorded pickup amount: not final, and
    // pickup is never presented as free by default.
    public const PICKUP_GRAND_TOTAL_NOT_FINAL_TEXT = 'الإجمالي لا يشمل تكلفة الاستلام، وتكلفة الاستلام تتحدد بعد التأكيد، والمبلغ ليس نهائيًا';

    public function __construct(private ?SettingsRepository $settings = null)
    {
        $this->settings ??= app(SettingsRepository::class);
    }

    /** @return array{amount:?string,status:string,text:?string} */
    public function quote(?string $governorate, string $netAfterDiscounts): array
    {
        $rate = $this->findRate($governorate);

        if ($rate !== null) {
            if ($rate->free_over_amount !== null
                && Money::compare($netAfterDiscounts, (string) $rate->free_over_amount) >= 0) {
                return ['amount' => '0.00', 'status' => 'free_confirmed', 'text' => null];
            }

            return ['amount' => Money::normalize((string) $rate->amount), 'status' => 'quoted', 'text' => null];
        }

        return ['amount' => null, 'status' => 'pending_confirmation', 'text' => self::UNKNOWN_TEXT];
    }

    /**
     * Delivery + pickup options. $netAfterDiscounts is server-computed
     * (cart quote) when known; without it free-shipping eligibility is
     * reported as null (unknown), never guessed from client input.
     *
     * @return array{delivery:array,pickup:array}
     */
    public function options(?string $governorate = null, ?string $netAfterDiscounts = null): array
    {
        $rate = $this->findRate($governorate);

        if ($rate === null) {
            $delivery = [
                'method' => 'delivery',
                'available' => false,
                'amount' => null,
                'status' => 'pending_confirmation',
                'text' => self::UNKNOWN_TEXT,
                'zone_name_ar' => null,
                'zone_name_en' => null,
                'free_over_amount' => null,
                'free_applied' => null,
            ];
        } else {
            $freeApplied = null;
            $amount = Money::normalize((string) $rate->amount);
            $status = 'quoted';
            if ($rate->free_over_amount !== null && $netAfterDiscounts !== null) {
                $freeApplied = Money::compare($netAfterDiscounts, (string) $rate->free_over_amount) >= 0;
                if ($freeApplied) {
                    $amount = '0.00';
                    $status = 'free_confirmed';
                }
            }
            $delivery = [
                'method' => 'delivery',
                'available' => true,
                'amount' => $amount,
                'status' => $status,
                'text' => null,
                'zone_name_ar' => $rate->zone->name_ar,
                'zone_name_en' => $rate->zone->name_en,
                'free_over_amount' => $rate->free_over_amount !== null
                    ? Money::normalize((string) $rate->free_over_amount) : null,
                'free_applied' => $freeApplied,
            ];
        }

        return ['delivery' => $delivery, 'pickup' => $this->pickupOption()];
    }

    public function pickupAvailable(): bool
    {
        return $this->pickupOption()['available'];
    }

    /**
     * Pickup is available only when operations enabled it and recorded
     * where from (label or address). Amount: recorded pickup_amount or
     * null = not yet confirmed (display UNKNOWN_TEXT, never 0).
     */
    public function pickupOption(): array
    {
        $labelAr = $this->settingText('pickup_label_ar');
        $addressAr = $this->settingText('pickup_address_ar');
        $available = $this->settings->boolean('pickup_enabled')
            && ($labelAr !== null || $addressAr !== null);

        $amountRaw = $this->settings->get('pickup_amount');
        $amount = null;
        $status = 'pending_confirmation';
        if ($available && $amountRaw !== null && $amountRaw !== ''
            && is_numeric((string) $amountRaw)) {
            $amount = Money::normalize((string) $amountRaw);
            $status = Money::compare($amount, '0') === 0 ? 'free_confirmed' : 'quoted';
        }

        return [
            'method' => 'pickup',
            'available' => $available,
            'amount' => $available ? $amount : null,
            'status' => $available ? $status : 'unavailable',
            'text' => $available && $amount === null ? self::UNKNOWN_TEXT : null,
            'label_ar' => $available ? $labelAr : null,
            'label_en' => $available ? $this->settingText('pickup_label_en') : null,
            'address_ar' => $available ? $addressAr : null,
            'address_en' => $available ? $this->settingText('pickup_address_en') : null,
            'instructions_ar' => $available ? $this->settingText('pickup_instructions_ar') : null,
            'instructions_en' => $available ? $this->settingText('pickup_instructions_en') : null,
        ];
    }

    /**
     * Active zones with the currently-effective rate summary (display
     * only; the binding amount always comes from the cart quote).
     *
     * @return list<array{name_ar:string,name_en:?string,governorates:array,amount:?string,free_over_amount:?string,status:string,text:?string}>
     */
    public function zones(): array
    {
        $zones = ShippingZone::query()
            ->where('status', 'active')
            ->with(['rates' => fn ($q) => $q
                ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->orderBy('id')])
            ->orderBy('id')
            ->get();

        return $zones->map(function (ShippingZone $zone) {
            $rate = $zone->rates->first();

            return [
                'name_ar' => $zone->name_ar,
                'name_en' => $zone->name_en,
                'governorates' => array_values($zone->governorates ?? []),
                'amount' => $rate !== null ? Money::normalize((string) $rate->amount) : null,
                'free_over_amount' => $rate !== null && $rate->free_over_amount !== null
                    ? Money::normalize((string) $rate->free_over_amount) : null,
                'status' => $rate !== null ? 'quoted' : 'pending_confirmation',
                'text' => $rate !== null ? null : self::UNKNOWN_TEXT,
            ];
        })->values()->all();
    }

    private function findRate(?string $governorate): ?ShippingRate
    {
        if ($governorate === null || $governorate === '') {
            return null;
        }

        return ShippingRate::query()
            ->whereHas('zone', fn ($q) => $q->where('status', 'active'))
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->with('zone')
            ->get()
            ->first(fn (ShippingRate $r) => in_array($governorate, $r->zone->governorates ?? [], true));
    }

    private function settingText(string $key): ?string
    {
        $value = $this->settings->get($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
