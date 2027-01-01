# Commerce API additions (payments, shipping/pickup, WhatsApp, reviews, journal)

Base `/api/v1`, session + CSRF (`web` group) as before. Envelope
`{data: ...}` / errors `{error:{code,message_ar,details}}`. All money is
server-computed decimal strings; client money fields are rejected
(`PRICE_MISMATCH`). Brand name is **PENDING**; no client input (50ML
price, offers, WhatsApp number, payment/shipping providers, hosting) is
invented anywhere below — unconfigured things answer honestly
unavailable/null.

Dependency order: **586 → 597 → 603 → PHASE 05 → finder-fields → this
commerce slice** (migration `2027_01_01_000012`). Confirm migration
`..._000011_...` exists before applying.

## Payments (COD/manual placeholders only — no gateway)

Drivers implement `App\Services\Payments\PaymentDriver`, registered in
`config/savera.php` `payment_drivers`. Availability is an operations
setting, default off:

| Setting | Effect |
|---|---|
| `payment_cod_enabled` | enables cash on delivery |
| `payment_manual_enabled` + `payment_manual_instructions_ar` | enables manual transfer (both required; instructions are client data, never invented) |
| `payment_callback_providers` (config, null default) | when set to a list, unknown callback providers are refused `404 PROVIDER_NOT_ALLOWED` before signature handling; null keeps legacy signed-callback behaviour |

- `GET /payments/options` (throttle 60/min) →
  `{data:{methods:[{method,label_ar,label_en,available,reason_ar,instructions_ar,instructions_en}]}}`.
  Instructions appear only for available methods with recorded copy.
- `POST /orders/{publicId}/payments` (throttle 10/min; owner session or
  `X-Order-Phone`, else same 404 as missing)
  `{method, idempotency_key?}` (or `Idempotency-Key` header) →
  `201` new intent / `200` idempotent return of the existing one.
  Amount is always the order's final `grand_total`.
  Errors: `422 PAYMENT_METHOD_UNKNOWN`, `422 PAYMENT_METHOD_UNAVAILABLE`,
  `422 PAYMENT_AMOUNT_NOT_FINAL` (shipping unknown — no provisional
  amounts), `422 ORDER_CANCELLED`, `409 ALREADY_PAID`,
  `409 IDEMPOTENCY_KEY_REUSED` (same provider + same key, different
  order; keys are provider-scoped since the checkout-wiring slice,
  migration `..._000013_...` — see `docs/checkout-wiring-api.md`).
- `GET /orders/{publicId}/payments` (throttle 20/min) → payments with
  customer-visible history (no actor ids, no metadata, no keys).
- `POST /admin/orders/{publicId}/payments/{paymentId}/transition`
  (account middleware: guest `401`; non-admin `403 FORBIDDEN`, staff
  included) `{to, note?}`. State machine:
  `pending → paid|failed|cancelled`, `paid → refunded`; anything else
  `422 INVALID_PAYMENT_TRANSITION`. Marking paid re-verifies amount +
  currency against the current grand total (`409 PAYMENT_AMOUNT_MISMATCH`).
  Every transition writes `payment_status_history` + audit log in the
  same transaction and syncs `orders.payment_status`.
- Order payloads gain `payment_method` / `delivery_method` (null = not
  recorded). Checkout confirm did not accept a method choice in this
  slice; the checkout-wiring slice wires optional selection into
  confirm (see `docs/checkout-wiring-api.md`). No client endpoint can
  mark anything paid.

## Shipping + pickup (display; binding amount stays in cart quote)

- `GET /shipping/options?governorate=` (throttle 60/min) →
  `{data:{delivery:{...}, pickup:{...}}}`. Delivery uses recorded
  active zones/rates only; unknown governorate/zone/rate →
  `available:false, amount:null, text:«يتحدد بعد التأكيد»` (never 0).
  `free_applied` is null here because eligibility needs the
  server-computed cart net (cart quote remains authoritative).
- `GET /shipping/zones` → active zones with current rate summaries +
  the pickup option.
- Pickup exists only when `pickup_enabled` is true **and** a label or
  address is recorded (`pickup_label_ar/en`, `pickup_address_ar/en`,
  `pickup_instructions_ar/en`). `pickup_amount` unrecorded → amount
  null + «يتحدد بعد التأكيد»; pickup is never assumed free. An explicit
  recorded `0.00` is `free_confirmed`.
- Admin CRUD: Filament Shipping Zones/Rates (admin-only) +
  `ShippingZoneRequest`/`ShippingRateRequest` for the future admin.
  Tables ship empty; no fee is seeded.

## WhatsApp order path

- `GET /orders/{publicId}/whatsapp` (throttle 20/min; owner/phone, else
  404) → `{data:{available, reason, url, message, message_ar}}`.
  Number source: settings `brand_whatsapp_number`, else config
  `savera.brand_whatsapp_number` — both null until the client confirms.
  Unconfigured → `available:false, reason:"whatsapp_not_configured",
  url:null`. Recorded-but-invalid → `reason:"whatsapp_invalid_configuration"`,
  url null. Configured → `url:"https://wa.me/<digits>?text=<summary>"`.
  The summary is built from order snapshots, keeps unknown shipping
  explicitly not-final, and excludes customer phone/email/address.
  Greeting is neutral while `savera.brand_name` is null (name PENDING).
- `GET /checkout/config` gains `whatsapp_available` and
  `pickup_available` booleans (the number itself is never exposed).

## Reviews (moderated; approved-only public)

- `GET /products/{slug}/reviews?locale=&per_page=&page=` (throttle
  60/min) → approved reviews + `summary:{count, average_rating,
  rating_counts}` (`average_rating` null when count is 0) + pagination
  meta (search shape). Hidden/draft product → 404.
- `POST /products/{slug}/reviews` (throttle 5/min)
  `{author_name, author_email (guests required), rating 1..5, locale
  ar|en, title?, body, order_public_id?}` + optional `X-Order-Phone`.
  → `201 {data:{id,status:"pending",verified_purchase,message_ar}}`.
  Nothing publishes instantly. `verified_purchase` is set only when the
  order passes the owner/phone check, contains the product, and is
  confirmed/preparing/shipped/delivered; failed evidence stores no order
  link. Client-sent `status`/`verified_purchase` are ignored. One live
  (pending/approved) review per user or guest email per product
  (`422 REVIEW_ALREADY_EXISTS`); rejected reviews may be resubmitted.
  Copy lands in `title_ar/body_ar` or `title_en/body_en` by submitted
  locale; public shape exposes localized `title`/`body` with fallback
  plus both columns. `author_email`/moderation data never publish.
- `POST /admin/reviews/{id}/moderate` (guest 401, non-admin 403)
  `{status: pending|approved|rejected, note?}` — audited, idempotent.
  Filament moderation queue mirrors this; reviews cannot be created
  from admin (`canCreate` false).

## Journal (published-only public; admin CRUD)

- `GET /journal/categories?locale=` → active categories with published
  article counts.
- `GET /journal/articles?category=<slug>&locale=&per_page=&page=` →
  published, non-scheduled articles (featured first, then newest);
  list carries excerpts, not bodies. Unknown/inactive category slug →
  honest empty `data: []` with meta.
- `GET /journal/articles/{slug}?locale=` → detail with body. Draft,
  archived, future-scheduled, and missing are the same 404.
- Locale: `?locale=` / `X-Locale` / `Accept-Language`, default `ar`;
  explicit unsupported locale → `422 INVALID_LOCALE`. Fields fall back
  requested → ar → en → null; both `*_ar`/`*_en` columns are exposed.
- Writes: Filament Journal Articles/Categories (admin-only) +
  `JournalArticleRequest`/`JournalCategoryRequest` (admin-only
  authorize, slug/status validation, publishing requires a body in at
  least one locale). No public write route. Tables ship empty — no
  seeded articles or categories.

## Not in this slice

Real payment gateway + provider choice, review helpfulness/photos,
journal tags/search, frontend rendering. (Checkout-confirm method
selection was wired by the later checkout-wiring slice.) All wait on
client inputs or their own slices; nothing above fakes them.
