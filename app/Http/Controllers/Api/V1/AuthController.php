<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\User;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;

/**
 * Customer accounts (optional for buying — guests can order). Session +
 * CSRF on the same domain; no API-token package by default (spec §4.1).
 * A guest cart merges into the account cart on login/register (AC-CART-03).
 */
class AuthController extends Controller
{
    public function __construct(private CartService $carts) {}

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'guest_cart_id' => ['sometimes', 'nullable', 'string'],
        ]);

        $user = User::query()->create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'phone' => $validated['phone'] ?? null,
            'role' => 'customer',
        ]);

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

        if (! Auth::attempt(['email' => $validated['email'], 'password' => $validated['password']])) {
            throw new SaveraApiException('INVALID_CREDENTIALS', 'بيانات الدخول مش صح.', 401);
        }
        $request->session()->regenerate();
        $user = $request->user();
        $cart = $this->mergeGuestCart($request, $user, $validated['guest_cart_id'] ?? null);

        return response()->json([
            'data' => $this->presentUser($user),
            'cart' => $this->carts->present($cart),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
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
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role,
        ];
    }
}
