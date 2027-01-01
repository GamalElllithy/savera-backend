<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Customer-facing payment shape. No idempotency key, no metadata, no
 * provider reference internals beyond the method/status/amount the
 * customer needs. History actor ids are never exposed.
 */
class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'method' => $this->method,
            'status' => $this->status,
            'amount' => Money::normalize((string) $this->amount),
            'currency' => $this->currency,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'history' => $this->whenLoaded('statusHistory', fn () => $this->statusHistory
                ->map(fn ($h) => [
                    'from_status' => $h->from_status,
                    'to_status' => $h->to_status,
                    'created_at' => $h->created_at?->toIso8601String(),
                ])->values()),
        ];
    }
}
