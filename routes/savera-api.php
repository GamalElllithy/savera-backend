<?php

use App\Http\Controllers\Api\V1\AccountController;
use App\Http\Controllers\Api\V1\AdminAccountController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\CustomerAddressController;
use App\Http\Controllers\Api\V1\CartController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\ContactMessageController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentCallbackController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\PasswordResetController;
use App\Http\Controllers\Api\V1\ProductSearchController;
use App\Http\Controllers\Api\V1\JournalController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\ProductReviewController;
use App\Http\Controllers\Api\V1\ShippingController;
use App\Http\Controllers\Api\V1\WhatsAppOrderController;
use App\Http\Controllers\Api\V1\WishlistController;
use App\Http\Controllers\Api\V1\WorldController;
use App\Http\Middleware\RequireAccountAuthentication;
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

        // PHASE 05 foundation: collections + search (public, active only).
        // Locale via ?locale= / X-Locale / Accept-Language (LocaleResolver).
        Route::get('/collections', [CollectionController::class, 'index']);
        Route::get('/collections/{slug}', [CollectionController::class, 'show']);
        Route::get('/search', [ProductSearchController::class, 'index'])
            ->middleware('throttle:60,1');

        // PHASE 05/07 account: session auth + CSRF (web group), owner-scoped.
        // Guests get 401 JSON for every Accept header (custom middleware,
        // not stock 'auth': that redirects browser guests to a named
        // 'login' route this package does not define, which 500s).
        // Another customer's id gets the same 404 as missing.
        Route::middleware(RequireAccountAuthentication::class)->group(function () {
            Route::get('/account/addresses', [CustomerAddressController::class, 'index']);
            Route::post('/account/addresses', [CustomerAddressController::class, 'store'])
                ->middleware('throttle:30,1');
            Route::get('/account/addresses/{id}', [CustomerAddressController::class, 'show'])
                ->whereNumber('id');
            Route::patch('/account/addresses/{id}', [CustomerAddressController::class, 'update'])
                ->whereNumber('id')->middleware('throttle:30,1');
            Route::delete('/account/addresses/{id}', [CustomerAddressController::class, 'destroy'])
                ->whereNumber('id');
            Route::post('/account/addresses/{id}/default', [CustomerAddressController::class, 'makeDefault'])
                ->whereNumber('id')->middleware('throttle:30,1');

            Route::get('/account/wishlist', [WishlistController::class, 'index']);
            Route::post('/account/wishlist', [WishlistController::class, 'store'])
                ->middleware('throttle:30,1');
            Route::delete('/account/wishlist/{id}', [WishlistController::class, 'destroy'])
                ->whereNumber('id');

            // Accounts slice: own profile (no {id} — own account only).
            Route::get('/account/me', [AccountController::class, 'me']);
            Route::patch('/account/profile', [AccountController::class, 'updateProfile'])
                ->middleware('throttle:30,1');
            Route::post('/account/password', [AccountController::class, 'changePassword'])
                ->middleware('throttle:10,1');
        });

        Route::post('/carts', [CartController::class, 'store']);
        Route::get('/carts/{publicId}', [CartController::class, 'show']);
        Route::post('/carts/{publicId}/items', [CartController::class, 'upsertItem']);
        Route::delete('/carts/{publicId}/items/{variantId}', [CartController::class, 'removeItem']);
        Route::post('/carts/{publicId}/coupon', [CartController::class, 'applyCoupon'])
            ->middleware('throttle:20,1');
        Route::delete('/carts/{publicId}/coupon', [CartController::class, 'removeCoupon']);
        Route::post('/carts/{publicId}/quote', [CartController::class, 'quote']);

        Route::get('/checkout/config', [CheckoutController::class, 'config']);
        Route::post('/checkout/confirm', [CheckoutController::class, 'confirm'])
            ->middleware('throttle:20,1');

        // Throttled: the phone check is a credential guess surface.
        Route::get('/orders/{publicId}', [OrderController::class, 'show'])
            ->middleware('throttle:20,1');

        // Contact-message producer for the admin inbox (was read-only
        // with nothing able to create a message).
        Route::post('/contact-messages', [ContactMessageController::class, 'store'])
            ->middleware('throttle:5,1');
        // Deliberately no client endpoint mutates order state or amount (AC-PAY-04).

        // Commerce slice: payments (COD/manual placeholders only),
        // shipping/pickup display, WhatsApp order path, reviews, journal.
        // Payment/shipping availability is honest-null until operations
        // record real inputs; no route here marks anything paid.
        Route::get('/payments/options', [PaymentController::class, 'options'])
            ->middleware('throttle:60,1');
        Route::get('/orders/{publicId}/payments', [PaymentController::class, 'index'])
            ->middleware('throttle:20,1');
        Route::post('/orders/{publicId}/payments', [PaymentController::class, 'store'])
            ->middleware('throttle:10,1');
        Route::get('/orders/{publicId}/whatsapp', [WhatsAppOrderController::class, 'show'])
            ->middleware('throttle:20,1');

        Route::get('/shipping/options', [ShippingController::class, 'options'])
            ->middleware('throttle:60,1');
        Route::get('/shipping/zones', [ShippingController::class, 'zones'])
            ->middleware('throttle:60,1');

        Route::get('/products/{slug}/reviews', [ProductReviewController::class, 'index'])
            ->middleware('throttle:60,1');
        Route::post('/products/{slug}/reviews', [ProductReviewController::class, 'store'])
            ->middleware('throttle:5,1');

        Route::get('/journal/categories', [JournalController::class, 'categories'])
            ->middleware('throttle:60,1');
        Route::get('/journal/articles', [JournalController::class, 'index'])
            ->middleware('throttle:60,1');
        Route::get('/journal/articles/{slug}', [JournalController::class, 'show'])
            ->middleware('throttle:60,1');

        // Worlds slice (Brand seq 901): editorial discovery, separate
        // from collections. Public listing serves published + hero
        // documented + non-empty worlds only (World::publiclyVisible);
        // draft/empty/undocumented/missing are the same 404. Writes are
        // admin-only (Filament + WorldRequest); no public write route.
        Route::get('/worlds', [WorldController::class, 'index'])
            ->middleware('throttle:60,1');
        Route::get('/worlds/{slug}', [WorldController::class, 'show'])
            ->middleware('throttle:60,1');

        // Admin-only mutations (account middleware: guest = 401 JSON;
        // non-admin account = 403 in controller + service). Journal and
        // shipping-zone/rate CRUD live in the admin UI (Filament) with
        // admin-only FormRequests; no public write route exists.
        Route::middleware(RequireAccountAuthentication::class)->group(function () {
            Route::post('/admin/orders/{publicId}/payments/{paymentId}/transition',
                [PaymentController::class, 'adminTransition'])
                ->whereNumber('paymentId')->middleware('throttle:30,1');
            Route::post('/admin/reviews/{id}/moderate',
                [ProductReviewController::class, 'moderate'])
                ->whereNumber('id')->middleware('throttle:30,1');

            // Accounts slice: admin-only account management (guest 401
            // here, customer/staff 403 via SaveraAdminPolicy in the
            // controller). Creation is by invitation link; no endpoint
            // accepts or returns a password/token.
            Route::get('/admin/accounts', [AdminAccountController::class, 'index']);
            Route::post('/admin/accounts', [AdminAccountController::class, 'store'])
                ->middleware('throttle:10,1');
            Route::post('/admin/accounts/{id}/disable', [AdminAccountController::class, 'disable'])
                ->whereNumber('id')->middleware('throttle:30,1');
            Route::post('/admin/accounts/{id}/reactivate', [AdminAccountController::class, 'reactivate'])
                ->whereNumber('id')->middleware('throttle:30,1');
            Route::patch('/admin/accounts/{id}/role', [AdminAccountController::class, 'updateRole'])
                ->whereNumber('id')->middleware('throttle:30,1');
            Route::post('/admin/accounts/{id}/password-reset', [AdminAccountController::class, 'sendPasswordReset'])
                ->whereNumber('id')->middleware('throttle:10,1');
        });

        Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
        Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        // Accounts slice: password broker. Enumeration-safe responses;
        // mail delivery is a host requirement (docs/accounts-api.md).
        Route::post('/auth/forgot-password', [PasswordResetController::class, 'forgot'])
            ->middleware('throttle:5,1');
        Route::post('/auth/reset-password', [PasswordResetController::class, 'reset'])
            ->middleware('throttle:10,1');
    });

    // Server-to-server, signature-authenticated: no session, no CSRF.
    Route::post('/payments/callback/{provider}', [PaymentCallbackController::class, 'handle'])
        ->middleware('throttle:60,1');
});
