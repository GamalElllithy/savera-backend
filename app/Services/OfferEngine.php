<?php

namespace App\Services;

use App\Exceptions\SaveraApiException;
use App\Models\Offer;
use Illuminate\Support\Collection;

/**
 * Deterministic cheapest-for-the-customer offer engine (spec §5.1-5.3).
 *
 * Input lines:  [['variant_id'=>int,'quantity'=>int,'unit_price'=>string], ...]
 * Prices always come from the database at call time; nothing here knows a
 * product price. Each unit is consumed by at most one exclusive offer.
 * Stackable percentage/fixed offers apply afterwards on the discounted
 * eligible base. Tie-break: larger discount, then smaller priority number,
 * then offer code A-Z — same input, same output, always.
 *
 * Implementation choices where the spec is silent (flagged for Jody's review,
 * not client inputs): "second half price" discounts half of the cheaper of
 * the two units; buy-X-get-Y discounts the cheapest Y units in the group;
 * percentage/fixed offers consume one eligible unit per application unless
 * stackable. A bundle whose price is not cheaper than its units is never
 * applied (spec §5.1).
 */
class OfferEngine
{
    /** @var array<int,string> variant_id => unit price */
    private array $prices = [];

    /** @var array<string,array> memoised best suffix by remaining-units key */
    private array $memo = [];

    /**
     * @param  array<int,array{variant_id:int,quantity:int,unit_price:string}>  $lines
     * @param  Collection<int,Offer>  $offers  currently active offers only
     * @return array{discount_total:string,adjustments:array<int,array>,line_discounts:array<int,string>}
     */
    public function evaluate(array $lines, Collection $offers): array
    {
        $this->prices = [];
        $remaining = [];
        foreach ($lines as $line) {
            $this->prices[$line['variant_id']] = Money::normalize($line['unit_price']);
            $remaining[$line['variant_id']] = ($remaining[$line['variant_id']] ?? 0) + $line['quantity'];
        }
        ksort($remaining);
        $this->memo = [];

        $exclusive = $offers->reject(fn (Offer $o) => $o->stackable
            && in_array($o->type, ['percentage', 'fixed_amount'], true))->values();
        $stackable = $offers->filter(fn (Offer $o) => $o->stackable
            && in_array($o->type, ['percentage', 'fixed_amount'], true))
            ->sortBy([['priority', 'asc'], ['code', 'asc']])->values();

        $best = $this->search($remaining, $exclusive);
        $applications = $best['applications'];

        // Allocate exclusive discounts to lines, then apply stackable offers
        // on the discounted eligible base.
        $lineDiscounts = $this->allocate($applications);
        foreach ($stackable as $offer) {
            $eligible = $offer->eligibleVariantIds();
            $base = '0.00';
            foreach ($lines as $line) {
                if ($eligible === [] || in_array($line['variant_id'], $eligible, true)) {
                    $lineTotal = Money::mul($this->prices[$line['variant_id']], $line['quantity']);
                    $base = Money::add($base, Money::sub($lineTotal, $lineDiscounts[$line['variant_id']] ?? '0.00'));
                }
            }
            if (Money::compare($base, '0.00') <= 0) {
                continue;
            }
            $discount = $offer->type === 'percentage'
                ? Money::percentOf($base, (string) ($offer->config['percent'] ?? '0'))
                : Money::min((string) ($offer->config['amount'] ?? '0'), $base);
            $discount = Money::clampDiscount($discount, $base);
            if (Money::compare($discount, '0.00') <= 0) {
                continue;
            }
            $applications[] = [
                'offer' => $offer,
                'discount' => $discount,
                'units' => [],
                'stackable_base' => $base,
            ];
            // Stackable discount is allocated proportionally at quote level;
            // keep it out of per-line exclusive allocation except for totals.
            $lineDiscounts = $this->allocateProportionally($lines, $eligible, $discount, $lineDiscounts);
        }

        $adjustments = [];
        $total = '0.00';
        foreach ($applications as $app) {
            $total = Money::add($total, $app['discount']);
            $key = $app['offer']->id;
            if (! isset($adjustments[$key])) {
                $adjustments[$key] = [
                    'offer' => $app['offer'],
                    'amount' => '0.00',
                    'applications' => 0,
                    'units' => [],
                ];
            }
            $adjustments[$key]['amount'] = Money::add($adjustments[$key]['amount'], $app['discount']);
            $adjustments[$key]['applications']++;
            foreach ($app['units'] as $variantId => $qty) {
                $adjustments[$key]['units'][$variantId] = ($adjustments[$key]['units'][$variantId] ?? 0) + $qty;
            }
        }

        return [
            'discount_total' => $total,
            'adjustments' => array_values($adjustments),
            'line_discounts' => $lineDiscounts,
        ];
    }

    /** Reject saving an active offer whose priority conflicts (spec §5.3). */
    public static function assertNoPriorityConflict(Offer $candidate, Collection $activeOffers): void
    {
        foreach ($activeOffers as $other) {
            if ($other->id !== null && $candidate->id !== null && $other->id === $candidate->id) {
                continue;
            }
            if ($other->priority !== $candidate->priority) {
                continue;
            }
            $overlap = array_intersect($candidate->eligibleVariantIds(), $other->eligibleVariantIds()) !== [];
            $bothExclusive = ! $candidate->stackable && ! $other->stackable;
            if ($overlap || $bothExclusive) {
                throw new SaveraApiException(
                    'OFFER_PRIORITY_CONFLICT',
                    'فيه عرض نشط تاني بنفس الأولوية وبيتعارض مع العرض ده. غيّر الأولوية قبل الحفظ.',
                    422,
                    ['conflicting_offer_code' => $other->code, 'priority' => $candidate->priority]
                );
            }
        }
    }

    /** Boot/config validation: fail loudly if conflicting data got in anyway. */
    public static function validateActiveOffers(Collection $activeOffers): void
    {
        foreach ($activeOffers as $offer) {
            self::assertNoPriorityConflict($offer, $activeOffers);
        }
    }

    private function search(array $remaining, Collection $offers): array
    {
        $key = json_encode($remaining);
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $best = ['discount' => '0.00', 'applications' => []];

        foreach ($offers as $offer) {
            foreach ($this->applicationsFor($offer, $remaining) as $application) {
                $next = $remaining;
                foreach ($application['units'] as $variantId => $qty) {
                    $next[$variantId] -= $qty;
                    if ($next[$variantId] === 0) {
                        unset($next[$variantId]);
                    }
                }
                $suffix = $this->search($next, $offers);
                $candidate = [
                    'discount' => Money::add($application['discount'], $suffix['discount']),
                    'applications' => array_merge([$application], $suffix['applications']),
                ];
                if ($this->isBetter($candidate, $best)) {
                    $best = $candidate;
                }
            }
        }

        return $this->memo[$key] = $best;
    }

    private function isBetter(array $candidate, array $best): bool
    {
        $cmp = Money::compare($candidate['discount'], $best['discount']);
        if ($cmp !== 0) {
            return $cmp > 0;
        }
        $a = $this->descriptor($candidate['applications']);
        $b = $this->descriptor($best['applications']);
        foreach ($a as $i => $entry) {
            if (! isset($b[$i])) {
                return false;
            }
            if ($entry !== $b[$i]) {
                return $entry < $b[$i];
            }
        }

        return count($a) < count($b);
    }

    /** Sorted [priority, code] pairs for deterministic tie-breaking. */
    private function descriptor(array $applications): array
    {
        $pairs = array_map(fn ($app) => [$app['offer']->priority, $app['offer']->code], $applications);
        sort($pairs);

        return $pairs;
    }

    /** All ways one application of $offer can consume units from $remaining. */
    private function applicationsFor(Offer $offer, array $remaining): array
    {
        $config = $offer->config ?? [];
        $eligible = $offer->eligibleVariantIds();
        $result = [];

        switch ($offer->type) {
            case 'bundle_fixed_price':
                $variantId = (int) ($config['variant_id'] ?? 0);
                $qty = (int) ($config['quantity'] ?? 0);
                $bundlePrice = (string) ($config['bundle_price'] ?? '');
                if ($qty > 0 && $bundlePrice !== '' && ($remaining[$variantId] ?? 0) >= $qty
                    && isset($this->prices[$variantId])) {
                    $unitsTotal = Money::mul($this->prices[$variantId], $qty);
                    $discount = Money::sub($unitsTotal, Money::normalize($bundlePrice));
                    if (Money::compare($discount, '0.00') > 0) {
                        $result[] = ['offer' => $offer, 'discount' => $discount, 'units' => [$variantId => $qty]];
                    }
                }
                break;

            case 'second_half_price':
                $ids = array_values(array_filter($eligible, fn ($id) => ($remaining[$id] ?? 0) > 0));
                foreach ($ids as $i => $a) {
                    foreach (array_slice($ids, $i) as $b) {
                        if ($a === $b && $remaining[$a] < 2) {
                            continue;
                        }
                        $cheaper = Money::min($this->prices[$a], $this->prices[$b]);
                        $units = $a === $b ? [$a => 2] : [$a => 1, $b => 1];
                        $result[] = ['offer' => $offer, 'discount' => Money::half($cheaper), 'units' => $units];
                    }
                }
                break;

            case 'buy_x_get_y_free':
                $buy = (int) ($config['buy'] ?? 0);
                $get = (int) ($config['get'] ?? 0);
                if ($buy > 0 && $get > 0) {
                    foreach ($this->combinations($eligible, $remaining, $buy + $get) as $units) {
                        $unitPrices = [];
                        foreach ($units as $variantId => $qty) {
                            for ($n = 0; $n < $qty; $n++) {
                                $unitPrices[] = $this->prices[$variantId];
                            }
                        }
                        usort($unitPrices, fn ($x, $y) => Money::compare($x, $y));
                        $discount = '0.00';
                        foreach (array_slice($unitPrices, 0, $get) as $price) {
                            $discount = Money::add($discount, $price);
                        }
                        if (Money::compare($discount, '0.00') > 0) {
                            $result[] = ['offer' => $offer, 'discount' => $discount, 'units' => $units];
                        }
                    }
                }
                break;

            case 'percentage':
                foreach ($eligible as $variantId) {
                    if (($remaining[$variantId] ?? 0) > 0 && isset($this->prices[$variantId])) {
                        $discount = Money::percentOf($this->prices[$variantId], (string) ($config['percent'] ?? '0'));
                        if (Money::compare($discount, '0.00') > 0) {
                            $result[] = ['offer' => $offer, 'discount' => $discount, 'units' => [$variantId => 1]];
                        }
                    }
                }
                break;

            case 'fixed_amount':
                foreach ($eligible as $variantId) {
                    if (($remaining[$variantId] ?? 0) > 0 && isset($this->prices[$variantId])) {
                        $discount = Money::min((string) ($config['amount'] ?? '0'), $this->prices[$variantId]);
                        if (Money::compare($discount, '0.00') > 0) {
                            $result[] = ['offer' => $offer, 'discount' => $discount, 'units' => [$variantId => 1]];
                        }
                    }
                }
                break;
        }

        return $result;
    }

    /** All multisets of $size units drawn from eligible variants within stock. */
    private function combinations(array $eligible, array $remaining, int $size): array
    {
        $ids = array_values(array_filter($eligible, fn ($id) => ($remaining[$id] ?? 0) > 0 && isset($this->prices[$id])));
        $out = [];
        $walk = function (int $index, int $left, array $current) use (&$walk, $ids, $remaining, &$out) {
            if ($left === 0) {
                $out[] = $current;

                return;
            }
            if ($index >= count($ids)) {
                return;
            }
            $id = $ids[$index];
            for ($take = 0; $take <= min($left, $remaining[$id]); $take++) {
                $next = $current;
                if ($take > 0) {
                    $next[$id] = $take;
                }
                $walk($index + 1, $left - $take, $next);
            }
        };
        $walk(0, $size, []);

        return $out;
    }

    private function allocate(array $applications): array
    {
        $lineDiscounts = [];
        foreach ($applications as $app) {
            if ($app['units'] === []) {
                continue;
            }
            $weights = [];
            $totalWeight = '0.00';
            foreach ($app['units'] as $variantId => $qty) {
                $weights[$variantId] = Money::mul($this->prices[$variantId], $qty);
                $totalWeight = Money::add($totalWeight, $weights[$variantId]);
            }
            $allocated = '0.00';
            $variantIds = array_keys($weights);
            foreach ($variantIds as $i => $variantId) {
                if ($i === count($variantIds) - 1) {
                    $share = Money::sub($app['discount'], $allocated);
                } else {
                    $share = Money::roundRatio($app['discount'], $weights[$variantId], $totalWeight);
                    $allocated = Money::add($allocated, $share);
                }
                $lineDiscounts[$variantId] = Money::add($lineDiscounts[$variantId] ?? '0.00', $share);
            }
        }

        return $lineDiscounts;
    }

    private function allocateProportionally(array $lines, array $eligible, string $discount, array $lineDiscounts): array
    {
        $weights = [];
        $total = '0.00';
        foreach ($lines as $line) {
            if ($eligible !== [] && ! in_array($line['variant_id'], $eligible, true)) {
                continue;
            }
            $net = Money::sub(
                Money::mul($this->prices[$line['variant_id']], $line['quantity']),
                $lineDiscounts[$line['variant_id']] ?? '0.00'
            );
            if (Money::compare($net, '0.00') > 0) {
                $weights[$line['variant_id']] = $net;
                $total = Money::add($total, $net);
            }
        }
        if ($weights === [] || Money::compare($total, '0.00') <= 0) {
            return $lineDiscounts;
        }
        $allocated = '0.00';
        $ids = array_keys($weights);
        foreach ($ids as $i => $variantId) {
            $share = $i === count($ids) - 1
                ? Money::sub($discount, $allocated)
                : Money::roundRatio($discount, $weights[$variantId], $total);
            $allocated = Money::add($allocated, $share);
            $lineDiscounts[$variantId] = Money::add($lineDiscounts[$variantId] ?? '0.00', $share);
        }

        return $lineDiscounts;
    }
}
