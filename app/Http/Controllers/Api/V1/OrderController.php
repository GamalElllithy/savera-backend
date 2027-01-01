<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    /**
     * Owner (or holder of the order's public id + phone check) only.
     * Someone else's order is the same 404 as a missing one, and there is
     * deliberately no client mutation endpoint (AC-PAY-04). The access
     * rule lives in OrderAccess, shared with payments/WhatsApp.
     */
    public function show(Request $request, string $publicId): JsonResponse
    {
        $order = Order::query()->where('public_id', $publicId)->first();
        if ($order === null || ! OrderAccess::canView($request, $order)) {
            throw new SaveraApiException('NOT_FOUND', 'الطلب ده مش موجود.', 404);
        }

        return response()->json(['data' => OrderPresenter::present($order)]);
    }
}
