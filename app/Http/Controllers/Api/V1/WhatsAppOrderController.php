<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderAccess;
use App\Services\WhatsAppOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * WhatsApp order path (commerce slice). Owner/phone access only, same
 * 404 rule as the order itself. While the brand number is unconfirmed
 * the answer is an honest available:false with url null — the frontend
 * hides the button; it must never fall back to a hardcoded number. The
 * message preview is returned either way so the customer can copy it
 * manually if they choose (that is their action, not a fake link).
 */
class WhatsAppOrderController extends Controller
{
    public function __construct(private WhatsAppOrderService $whatsapp) {}

    public function show(Request $request, string $publicId): JsonResponse
    {
        $order = Order::query()->where('public_id', $publicId)->first();
        if ($order === null || ! OrderAccess::canView($request, $order)) {
            throw new SaveraApiException('NOT_FOUND', 'الطلب ده مش موجود.', 404);
        }

        $status = $this->whatsapp->status();

        return response()->json(['data' => [
            'available' => $status['available'],
            'reason' => $status['reason'],
            'url' => $status['available'] ? $this->whatsapp->link($order) : null,
            'message' => $this->whatsapp->message($order),
            'message_ar' => $status['available']
                ? 'تقدر تبعت ملخص الطلب على واتساب من اللينك ده.'
                : 'رقم واتساب البراند لسه ما اتأكدش، فمافيش لينك واتساب دلوقتي.',
        ]]);
    }
}
