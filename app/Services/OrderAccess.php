<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Request;

/**
 * Who may see/act on an order from the customer API: the owning
 * account, admin/staff, or a guest presenting the order's phone in the
 * X-Order-Phone header (Arabic-Indic digits accepted). Extracted from
 * OrderController in the commerce slice so payments and the WhatsApp
 * order path enforce the exact same rule instead of drifting copies.
 * Someone else's order must read as the same 404 as a missing one —
 * callers throw NOT_FOUND when this returns false.
 */
final class OrderAccess
{
    public static function canView(Request $request, Order $order): bool
    {
        $user = $request->user();
        if ($user !== null && ($order->user_id === $user->id || $user->isAdmin() || $user->isStaff())) {
            return true;
        }

        return self::phoneMatches($request->header('X-Order-Phone'), $order);
    }

    public static function phoneMatches(?string $phone, Order $order): bool
    {
        if ($phone === null || trim($phone) === '' || trim((string) $order->customer_phone) === '') {
            return false; // an empty phone must never match an empty phone
        }

        return PhoneNormalizer::toE164($phone)
            === PhoneNormalizer::toE164((string) $order->customer_phone);
    }
}
