<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PaymentCallbackService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentCallbackController extends Controller
{
    public function __construct(private PaymentCallbackService $callbacks) {}

    public function handle(Request $request, string $provider): JsonResponse
    {
        $validated = $request->validate([
            'provider_event_id' => ['required', 'string', 'max:190'],
            'event_type' => ['required', 'string', 'max:60'],
            'order_public_id' => ['sometimes', 'nullable', 'string'],
            // Required in effect for payment_succeeded: the service refuses
            // to mark paid without an amount matching the order total.
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'nullable', 'string', 'size:3'],
        ]);

        $result = $this->callbacks->handle(
            $provider,
            $request->getContent(),
            $request->header('X-Savera-Signature'),
            $validated
        );

        return response()->json(['data' => ['result' => $result['result']]]);
    }
}
