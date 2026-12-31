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
*/

Route::prefix('v1')->group(function () {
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

    Route::post('/payments/callback/{provider}', [PaymentCallbackController::class, 'handle'])
        ->middleware('throttle:60,1');
});
