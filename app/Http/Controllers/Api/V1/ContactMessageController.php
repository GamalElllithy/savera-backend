<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Producer for the admin messages inbox. The inbox existed with no way
 * for a customer message to ever arrive (panel5 product gap). Throttled
 * at the route (5/min); lengths capped; at least one reply channel
 * (email or phone) is required so a message is never a dead end.
 * No invented contact details are returned — the brand's WhatsApp number
 * stays a missing client input until supplied.
 */
class ContactMessageController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'body' => ['required', 'string', 'max:5000'],
        ]);

        if (empty($validated['email']) && empty($validated['phone'])) {
            throw ValidationException::withMessages([
                'email' => 'سيب إيميل أو رقم موبايل عشان نقدر نرد عليك.',
            ]);
        }

        $message = ContactMessage::query()->create([
            'name' => trim($validated['name']),
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'body' => trim($validated['body']),
        ]);

        return response()->json([
            'data' => [
                'id' => $message->id,
                'received' => true,
                'message_ar' => 'رسالتك وصلت. هنرد عليك على البيانات اللي سيبتها.',
            ],
        ], 201);
    }
}
