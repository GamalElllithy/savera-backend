<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Exceptions\SaveraApiException;
use Illuminate\Http\Request;

/**
 * API contracts accept no price/discount/total from the client (spec §5.7).
 * Any such field that disagrees with the server is a 422 PRICE_MISMATCH;
 * since the server has not quoted yet at input time, presence of a money
 * field is itself rejected — there is no "small difference" threshold.
 */
trait RejectsClientMoney
{
    private array $moneyFields = [
        'price', 'unit_price', 'discount', 'discount_total', 'subtotal',
        'total', 'grand_total', 'shipping_amount', 'tax_amount', 'amount',
    ];

    protected function rejectClientMoneyFields(Request $request): void
    {
        foreach ($this->moneyFields as $field) {
            if ($request->has($field)) {
                throw new SaveraApiException(
                    'PRICE_MISMATCH',
                    'الأسعار والإجماليات بتتحسب على السيرفر بس.',
                    422,
                    ['field' => $field]
                );
            }
        }
    }
}
