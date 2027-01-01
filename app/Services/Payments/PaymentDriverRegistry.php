<?php

namespace App\Services\Payments;

/**
 * Resolves payment drivers from config('savera.payment_drivers')
 * (key => driver class). Unknown keys resolve to null and are refused
 * by PaymentService — a client-supplied method string can never invent
 * a provider. Registering a future gateway driver is a config entry
 * plus its own slice; nothing here hardcodes a provider.
 */
class PaymentDriverRegistry
{
    /** @return array<string, PaymentDriver> */
    public function drivers(): array
    {
        $map = (array) config('savera.payment_drivers', []);
        $drivers = [];
        foreach ($map as $key => $class) {
            if (is_string($class) && is_subclass_of($class, PaymentDriver::class)) {
                $drivers[(string) $key] = app($class);
            }
        }

        return $drivers;
    }

    public function driver(string $key): ?PaymentDriver
    {
        return $this->drivers()[$key] ?? null;
    }

    /**
     * Public payment-options shape: every registered method with its
     * honest availability. Instructions are included only for available
     * methods, and only when recorded (manual) — never placeholder
     * account details.
     *
     * @return list<array{method:string,label_ar:string,label_en:string,available:bool,reason_ar:?string,instructions_ar:?string,instructions_en:?string}>
     */
    public function options(): array
    {
        $options = [];
        foreach ($this->drivers() as $driver) {
            $available = $driver->isAvailable();
            $options[] = [
                'method' => $driver->key(),
                'label_ar' => $driver->labelAr(),
                'label_en' => $driver->labelEn(),
                'available' => $available,
                'reason_ar' => $available ? null : $driver->unavailableReasonAr(),
                'instructions_ar' => $available ? $driver->instructionsAr() : null,
                'instructions_en' => $available ? $driver->instructionsEn() : null,
            ];
        }

        return $options;
    }
}
