<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Coupon;

/**
 * Coupon validation with distinct rejection codes (spec §5.6). The minimum
 * subtotal basis is a setting, not hardcoded behaviour; the rejection for a
 * missed minimum always carries the exact missing amount on the active basis.
 * Usage/per-customer limits are enforced again under the coupon row lock at
 * checkout — this service only evaluates price-side eligibility.
 */
class CouponService
{
    public function __construct(private SettingsRepository $settings) {}

    /**
     * @return string discount amount (decimal string)
     *
     * @throws SaveraApiException with a stable COUPON_* code
     */
    public function evaluate(Coupon $coupon, string $grossSubtotal, string $netAfterOffers): string
    {
        $now = now();

        if ($coupon->status !== 'active') {
            throw new SaveraApiException('COUPON_NOT_FOUND', 'الكوبون ده مش متاح.', 422, ['coupon_code' => $coupon->code]);
        }
        if ($coupon->starts_at !== null && $coupon->starts_at->gt($now)) {
            throw new SaveraApiException('COUPON_NOT_STARTED', 'الكوبون ده لسه ما بدأش.', 422, [
                'coupon_code' => $coupon->code,
                'starts_at' => $coupon->starts_at->toIso8601String(),
            ]);
        }
        if ($coupon->ends_at !== null && $coupon->ends_at->lte($now)) {
            throw new SaveraApiException('COUPON_EXPIRED', 'الكوبون ده انتهت صلاحيته.', 422, [
                'coupon_code' => $coupon->code,
                'ends_at' => $coupon->ends_at->toIso8601String(),
            ]);
        }
        if ($coupon->usage_limit !== null && $coupon->usage_count >= $coupon->usage_limit) {
            throw new SaveraApiException('COUPON_EXHAUSTED', 'الكوبون ده خلصت مرات استخدامه.', 422, [
                'coupon_code' => $coupon->code,
            ]);
        }

        $basis = $this->settings->get('coupon_min_basis') === 'gross_before_offers'
            ? $grossSubtotal
            : $netAfterOffers;

        if ($coupon->min_subtotal !== null && Money::compare($basis, (string) $coupon->min_subtotal) < 0) {
            $missing = Money::sub((string) $coupon->min_subtotal, $basis);
            throw new SaveraApiException(
                'COUPON_MIN_SUBTOTAL_NOT_MET',
                "ناقص {$missing} جنيه عشان الكوبون يشتغل.",
                422,
                [
                    'coupon_code' => $coupon->code,
                    'min_subtotal' => Money::normalize((string) $coupon->min_subtotal),
                    'missing_amount' => $missing,
                    'basis' => $this->settings->get('coupon_min_basis'),
                ]
            );
        }

        $discountBase = $netAfterOffers;
        $discount = $coupon->type === 'percentage'
            ? Money::percentOf($discountBase, (string) $coupon->value)
            : Money::min((string) $coupon->value, $discountBase);

        if ($coupon->max_discount !== null) {
            $discount = Money::min($discount, (string) $coupon->max_discount);
        }

        return Money::clampDiscount($discount, $discountBase);
    }

    /**
     * Stacking rule (AC-COUP-04): forbidden by default. When the global
     * setting and both coupons allow it, percentage applies first, then the
     * fixed amount on the remainder — a defined order, never incidental.
     *
     * @param  Coupon[]  $coupons
     * @return array<int,array{coupon:Coupon,discount:string}>
     */
    public function evaluateStack(array $coupons, string $grossSubtotal, string $netAfterOffers): array
    {
        if (count($coupons) > 1) {
            $allowed = (bool) $this->settings->get('coupon_stacking_enabled')
                && collect($coupons)->every(fn (Coupon $c) => $c->stackable_with_coupons);
            if (! $allowed) {
                throw new SaveraApiException(
                    'COUPON_STACKING_NOT_ALLOWED',
                    'مش ممكن استخدام أكتر من كوبون في نفس الطلب.',
                    422,
                    ['coupon_codes' => array_map(fn (Coupon $c) => $c->code, $coupons)]
                );
            }
        }

        $ordered = collect($coupons)
            ->sortBy(fn (Coupon $c) => $c->type === 'percentage' ? 0 : 1)
            ->values();

        $remaining = $netAfterOffers;
        $result = [];
        foreach ($ordered as $coupon) {
            $discount = $this->evaluate($coupon, $grossSubtotal, $remaining);
            $result[] = ['coupon' => $coupon, 'discount' => $discount];
            $remaining = Money::sub($remaining, $discount);
        }

        return $result;
    }

    public function findByCode(string $code): Coupon
    {
        $coupon = Coupon::query()->where('code', Coupon::normalizeCode($code))->first();
        if ($coupon === null) {
            throw new SaveraApiException('COUPON_NOT_FOUND', 'الكوبون ده مش موجود.', 422, [
                'coupon_code' => Coupon::normalizeCode($code),
            ]);
        }

        return $coupon;
    }
}
