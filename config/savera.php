<?php

/*
|--------------------------------------------------------------------------
| SAVERA configuration
|--------------------------------------------------------------------------
| Missing client inputs stay null / declared placeholders. Never replace a
| null below with an invented production value. Runtime values that the
| client/operations own live in the `settings` table (see SettingsRepository);
| this file only carries code-level defaults the spec itself defines and
| env-backed secrets (server-side only).
*/

return [
    'currency' => env('SAVERA_CURRENCY', 'EGP'),

    // Spec-defined defaults (settings table can override; client confirmation
    // still pending for both bases — spec §10 item 10).
    'coupon_min_basis' => env('SAVERA_COUPON_MIN_BASIS', 'net_after_offers'), // net_after_offers|gross_before_offers
    'coupon_guest_limit_basis' => env('SAVERA_COUPON_GUEST_LIMIT_BASIS', 'phone'), // phone|exempt
    'coupon_stacking_enabled' => (bool) env('SAVERA_COUPON_STACKING_ENABLED', false),

    // Missing production inputs: null until Gamal/operations/the client decide.
    // Tests inject fixture values through the settings table, never through here.
    'stock_reservation_ttl_minutes' => env('SAVERA_STOCK_RESERVATION_TTL_MINUTES'), // null = not configured
    'guest_cart_ttl_days' => env('SAVERA_GUEST_CART_TTL_DAYS'), // null = not configured

    // Tax: no assumed rate, no assumed inclusive/exclusive mode (spec §10 item 9).
    // Checkout is rejected while either is unrecorded in settings.
    'prices_include_tax' => null,
    'tax_rate' => null,

    // Client inputs that must not appear anywhere until supplied.
    'brand_whatsapp_number' => null,
    'checkout_button_color' => null,
    'customer_data_retention_days' => null,
    'privacy_consent_text_version' => null,

    // Phone normalisation default country (Egypt, per spec §4.8 examples).
    'default_phone_country_code' => env('SAVERA_PHONE_COUNTRY_CODE', '20'),

    // Payment callback verification secret, server-side only. No gateway is
    // wired in Phase 01; while this is empty every callback is rejected.
    'payment_callback_secret' => env('SAVERA_PAYMENT_CALLBACK_SECRET'),

    // Commerce slice: brand name is still PENDING. Null = neutral copy
    // everywhere (e.g. the WhatsApp greeting); never invent a name/logo.
    'brand_name' => env('SAVERA_BRAND_NAME'),

    // Registered payment drivers (method key => driver class). Only the
    // COD/manual placeholders ship; a real gateway joins here in its own
    // slice after the client chooses a provider. Availability itself is
    // an operations setting per driver (payment_cod_enabled /
    // payment_manual_enabled + recorded instructions), default off.
    'payment_drivers' => [
        'cod' => \App\Services\Payments\CodPaymentDriver::class,
        'manual' => \App\Services\Payments\ManualPaymentDriver::class,
    ],

    // Callback provider allowlist. Null = legacy behaviour (any provider
    // string, signature still required). Set to a list of provider keys
    // once a gateway is chosen so unknown providers are refused outright.
    'payment_callback_providers' => null,

    // Frontend product route used for canonical/OG URLs. Confirm with the
    // frontend before Phase 02; the current live site uses anchors only.
    'product_url_pattern' => env('SAVERA_PRODUCT_URL_PATTERN', '/products/{slug}'),
];
