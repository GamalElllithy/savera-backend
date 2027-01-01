<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\ShippingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Public shipping display endpoints (commerce slice). These never
 * accept money from the client and never invent a fee: unconfigured
 * delivery/pickup answers amount null + «يتحدد بعد التأكيد» (or
 * unavailable for pickup). The binding shipping amount for an order
 * still comes from the server cart quote, which knows the net total
 * for free-shipping thresholds.
 */
class ShippingController extends Controller
{
    public function __construct(private ShippingService $shipping) {}

    /** Delivery + pickup options for a governorate (display shape). */
    public function options(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'governorate' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        return response()->json([
            'data' => $this->shipping->options($validated['governorate'] ?? null),
        ]);
    }

    /** Active zones with current rate summaries. */
    public function zones(): JsonResponse
    {
        return response()->json([
            'data' => [
                'zones' => $this->shipping->zones(),
                'pickup' => $this->shipping->pickupOption(),
            ],
        ]);
    }
}
