<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentCallbackController;
use App\Http\Controllers\Api\V1\ProductController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SAVERA API v1 (spec §6)
|--------------------------------------------------------------------------
| Merge into the host app's routes/api.php (or require this file from it).
| Session + CSRF for the same domain; no API tokens by default (spec §4.1).
| Rate limits: auth, coupon, checkout and callback are throttled (AC-API-02).
|
| The browser-facing routes run under the 'web' middleware group so the
| session store is set on the request (AuthController regenerates /
| invalidates the session; cart/checkout/order read the session user).
| The api group alone is stateless and $request->session() throws
| "Session store not set on request". 'web' also brings CSRF verification:
| the same-domain frontend must send the X-XSRF-TOKEN header on mutations.
| The payment callback stays OUTSIDE 'web': it is a server-to-server call
| authenticated by signature (X-Savera-Signature), with no browser session
| and no CSRF token to present.
*/

Route::prefix('v1')->group(function () {
    Route::middleware('web')->group(function () {
        Route::get('/products', [ProductController::class, 'index']);
        Route::get('/products/{slug}', [ProductController::class, 'show']);

        Route::post('/carts', [CartController::class, 'store']);
        Route::get('/carts/{publicId}', [CartController::class, 'show']);
        Route::post('/carts/{publicId}/items', [CartController::class, 'upsertItem']);
        Route::delete('/carts/{publicId}/items/{variantId}', [CartController::class, 'removeItem']);
        Route::post('/carts/{publicId}/coupon', [CartController::class, 'applyCoupon'])
            ->middleware('throttle:20,1');
        Route::delete('/carts/{publicId}/coupon', [CartController::class, 'removeCoupon']);
        Route::post('/carts/{publicId}/quote', [CartController::class, 'quote']);

        Route::post('/checkout/confirm', [CheckoutController::class, 'confirm'])
            ->middleware('throttle:20,1');

        Route::get('/orders/{publicId}', [OrderController::class, 'show']);
        // Deliberately no client endpoint mutates order state or amount (AC-PAY-04).

        Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
        Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
        Route::post('/auth/logout', [AuthController::class, 'logout']);
    });

    // Server-to-server, signature-authenticated: no session, no CSRF.
    Route::post('/payments/callback/{provider}', [PaymentCallbackController::class, 'handle'])
        ->middleware('throttle:60,1');
});
