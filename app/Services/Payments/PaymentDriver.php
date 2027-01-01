<?php

namespace App\Services\Payments;

/**
 * Provider-agnostic payment driver contract (commerce slice).
 *
 * Only placeholder drivers ship today — cash on delivery and a manual
 * (offline transfer/wallet) flow — because the client has not chosen a
 * payment provider. A real gateway driver implements this same contract
 * later, in its own slice, with its credentials server-side only; it
 * must never be faked by relabelling a placeholder.
 *
 * Availability is an operations decision recorded in settings, not a
 * code default: while the enabling setting is null/false the driver
 * reports itself unavailable with an honest Arabic reason, and
 * PaymentService refuses to create intents for it.
 */
interface PaymentDriver
{
    /** Stable method key stored on payments.provider/method and orders.payment_method. */
    public function key(): string;

    public function labelAr(): string;

    public function labelEn(): string;

    /** True only when operations explicitly enabled this method. */
    public function isAvailable(): bool;

    /** Customer-facing reason when unavailable; null when available. */
    public function unavailableReasonAr(): ?string;

    /**
     * Recorded customer instructions (e.g. manual transfer details), or
     * null when operations have not recorded any. Never invented copy
     * presented as real account details.
     */
    public function instructionsAr(): ?string;

    public function instructionsEn(): ?string;

    /**
     * Whether this driver receives signed server-to-server callbacks.
     * Placeholder drivers never do; PaymentCallbackService stays the
     * intake for a future gateway driver.
     */
    public function supportsCallback(): bool;
}
