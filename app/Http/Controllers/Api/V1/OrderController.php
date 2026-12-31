<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    /**
     * Owner (or holder of the order's public id + phone check) only.
     * Someone else's order is the same 404 as a missing one, and there is
     * deliberately no client mutation endpoint (AC-PAY-04).
     */
    public function show(Request $request, string $publicId): JsonResponse
    {
        $order = Order::query()->where('public_id', $publicId)->first();
        if ($order === null || ! $this->canView($request, $order)) {
            throw new SaveraApiException('NOT_FOUND', 'الطلب ده مش موجود.', 404);
        }

        return response()->json(['data' => OrderPresenter::present($order)]);
    }

    private function canView(Request $request, Order $order): bool
    {
        $user = $request->user();
        if ($user !== null && ($order->user_id === $user->id || $user->isAdmin() || $user->isStaff())) {
            return true;
        }
        $phone = $request->header('X-Order-Phone');

        return $phone !== null
            && \App\Services\PhoneNormalizer::toE164($phone)
                === \App\Services\PhoneNormalizer::toE164($order->customer_phone);
    }
}
