<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\User;
use App\Services\AccountEmail;
use App\Services\AccountService;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * Customer accounts (optional for buying — guests can order). Session +
 * CSRF on the same domain; no API-token package by default (spec §4.1).
 * A guest cart merges into the account cart on login/register (AC-CART-03).
 *
 * Accounts slice hardening: emails are normalized (trim+lowercase) on
 * register and login alike; the password policy applies when a password
 * is set; role is forced to 'customer' and client-supplied role/status
 * fields are never read; disabled accounts get the same generic 401 as
 * wrong credentials; no remember-me cookie is issued on this endpoint
 * (the admin UI keeps its own remember choice — persistent customer
 * cookies are a product decision, not a silent default).
 *
 * Staff/admin CAN log in here (same user table, same session guard):
 * the admin surface stays separate (savera-admin-v2 login +
 * EnsureSaveraAdmin role gate), and this endpoint grants no admin
 * capability by itself — every admin route re-checks the role. A truly
 * separate admin guard is a host decision, documented in
 * docs/accounts-api.md.
 */
class AuthController extends Controller
{
    public function __construct(private CartService $carts) {}

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', AccountService::passwordRule()],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'guest_cart_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $email = AccountEmail::normalize($validated['email']);
        AccountEmail::assertAvailable($email);

        $user = new User();
        $user->forceFill([
            'name' => trim($validated['name']),
            'email' => $email,
            'password' => Hash::make($validated['password']),
            'phone' => AccountService::normalizePhone($validated['phone'] ?? null),
            'role' => 'customer',
            'disabled_at' => null,
        ])->save();

        Auth::login($user);
        $request->session()->regenerate();
        $cart = $this->mergeGuestCart($request, $user, $validated['guest_cart_id'] ?? null);

        return response()->json([
            'data' => $this->presentUser($user),
            'cart' => $this->carts->present($cart),
        ], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'guest_cart_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $email = AccountEmail::normalize($validated['email']);
        if (! Auth::attempt(['email' => $email, 'password' => $validated['password']])) {
            throw new SaveraApiException('INVALID_CREDENTIALS', 'بيانات الدخول مش صح.', 401);
        }
        $user = $request->user();
        if ($user->disabled_at !== null) {
            // Same generic error as wrong credentials: a disabled
            // account must not become an existence/status oracle.
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw new SaveraApiException('INVALID_CREDENTIALS', 'بيانات الدخول مش صح.', 401);
        }
        $request->session()->regenerate();
        $cart = $this->mergeGuestCart($request, $user, $validated['guest_cart_id'] ?? null);

        return response()->json([
            'data' => $this->presentUser($user),
            'cart' => $this->carts->present($cart),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        // Idempotent: guest or double logout is a 200, not an error.
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['data' => ['logged_out' => true]]);
    }

    private function mergeGuestCart(Request $request, User $user, ?string $guestCartId): Cart
    {
        if ($guestCartId !== null) {
            $guestCart = Cart::query()->where('public_id', $guestCartId)
                ->whereNull('user_id')->where('status', 'active')->first();
            $token = $request->header('X-Cart-Token');
            if ($guestCart !== null && $token !== null
                && hash_equals((string) $guestCart->guest_token_hash, hash('sha256', $token))) {
                return $this->carts->mergeGuestIntoUser($guestCart, $user);
            }
        }

        return $this->carts->cartForUser($user);
    }

    private function presentUser(User $user): array
    {
        return AccountService::present($user);
    }
}
