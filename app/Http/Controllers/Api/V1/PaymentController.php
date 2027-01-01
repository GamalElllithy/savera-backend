<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Api\V1\Concerns\RejectsClientMoney;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\PaymentResource;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderAccess;
use App\Services\Payments\PaymentDriverRegistry;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Payment options + intents (commerce slice). Only COD/manual
 * placeholder drivers exist; both report unavailable until operations
 * enable them, and no endpoint here can mark anything paid — status
 * changes are admin-only (adminTransition) or, for a future gateway,
 * the signed callback. Order access is the shared owner/phone rule;
 * someone else's order is the same 404 as a missing one.
 */
class PaymentController extends Controller
{
    use RejectsClientMoney;

    public function __construct(
        private PaymentDriverRegistry $drivers,
        private PaymentService $payments,
    ) {}

    /** Public method list with honest availability (no invented details). */
    public function options(): JsonResponse
    {
        return response()->json(['data' => ['methods' => $this->drivers->options()]]);
    }

    /** Payments + history for one order (owner/phone only). */
    public function index(Request $request, string $publicId): JsonResponse
    {
        $order = $this->resolveOrder($request, $publicId);
        $payments = $order->payments()->with('statusHistory')->get();

        return response()->json([
            'data' => PaymentResource::collection($payments)->resolve($request),
        ]);
    }

    /**
     * Create a payment intent. The amount is always the server-side
     * final grand_total; client money fields are rejected outright.
     * Idempotency-Key header or idempotency_key body field.
     */
    public function store(Request $request, string $publicId): JsonResponse
    {
        $this->rejectClientMoneyFields($request);
        $validated = $request->validate([
            'method' => ['required', 'string', 'max:40'],
            'idempotency_key' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);

        $order = $this->resolveOrder($request, $publicId);
        $payment = $this->payments->createIntent(
            $order,
            $validated['method'],
            $request->user(),
            $validated['idempotency_key'] ?? $request->header('Idempotency-Key'),
        );

        $driver = $this->drivers->driver($payment->method);

        return response()->json(['data' => array_merge(
            (new PaymentResource($payment->load('statusHistory')))->resolve($request),
            [
                'instructions_ar' => $driver?->instructionsAr(),
                'instructions_en' => $driver?->instructionsEn(),
            ]
        )], $payment->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Admin-only status change. Route sits behind the account-auth
     * middleware (guest = 401); non-admin accounts get 403 here and in
     * the service. Staff cannot mark payments paid.
     */
    public function adminTransition(Request $request, string $publicId, int $paymentId): JsonResponse
    {
        $validated = $request->validate([
            'to' => ['required', Rule::in(Payment::STATUSES)],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        if ($user === null || ! $user->isAdmin()) {
            throw new SaveraApiException('FORBIDDEN', 'تغيير حالة الدفع متاح للإدارة بس.', 403);
        }

        $order = Order::query()->where('public_id', $publicId)->first();
        $payment = $order !== null
            ? Payment::query()->where('order_id', $order->id)->whereKey($paymentId)->first()
            : null;
        if ($order === null || $payment === null) {
            throw new SaveraApiException('NOT_FOUND', 'الدفع ده مش موجود.', 404);
        }

        $payment = $this->payments->transition($payment, $validated['to'], $user, $validated['note'] ?? null);

        return response()->json([
            'data' => (new PaymentResource($payment->load('statusHistory')))->resolve($request),
        ]);
    }

    private function resolveOrder(Request $request, string $publicId): Order
    {
        $order = Order::query()->where('public_id', $publicId)->first();
        if ($order === null || ! OrderAccess::canView($request, $order)) {
            throw new SaveraApiException('NOT_FOUND', 'الطلب ده مش موجود.', 404);
        }

        return $order;
    }
}
