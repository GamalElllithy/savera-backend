# Checkout-wiring API additions (method selection + payment key scope)

Base `/api/v1`, session + CSRF (`web` group) as before. Envelope
`{data: ...}` / errors `{error:{code,message_ar,details}}`. All money is
server-computed decimal strings; client money fields are rejected
(`PRICE_MISMATCH`). Brand name is **PENDING**; no client input (50ML
price, offers, WhatsApp number, payment/shipping providers, pickup
place/fee, hosting) is invented anywhere below — unconfigured things
answer honestly unavailable/null, and COD/manual placeholders stay
disabled until operations enable them.

Dependency order: **586 → 597 → 603 → PHASE 05 → finder-fields →
commerce → this checkout-wiring slice** (migration
`2027_01_01_000013_scope_payment_idempotency_key_by_provider`). Confirm
migration `..._000012_...` exists before applying.

## Method selection at checkout confirm

`POST /checkout/confirm` (throttle 20/min, unchanged) gains two optional
fields; everything else about the payload is unchanged:

```json
{ "payment_method": "cod", "delivery_method": "pickup" }
```

- Both are **optional** for backward compatibility: omitted/null records
  no selection (`orders.payment_method` / `delivery_method` stay null =
  not recorded) and the legacy confirm flow is untouched, so checkout is
  never blocked while no payment driver is enabled yet. A storefront may
  require a choice in its UI once options are available; the API only
  validates an explicit choice.
- `payment_method` (string, max 40): must resolve to a registered driver
  in `config savera.payment_drivers` and be currently available per its
  recorded settings — the same gate as intent creation
  (`PaymentService::assertMethodAvailable`). Unknown →
  `422 PAYMENT_METHOD_UNKNOWN`; registered but unavailable (COD/manual
  not enabled, or manual without recorded
  `payment_manual_instructions_ar`) → `422 PAYMENT_METHOD_UNAVAILABLE`.
  A client-supplied string can never invent a provider.
- `delivery_method`: closed vocabulary `delivery|pickup` (anything else
  is a 422 validation error).
  - `delivery`: the existing path — recorded governorate rate prices it;
    an unrecorded rate keeps `shipping_amount: null`,
    `shipping_status: "pending_confirmation"`, `grand_total: null`,
    `grand_total_is_final: false` («يتحدد بعد التأكيد», never 0).
  - `pickup`: only while `pickup_enabled` is true **and** a label or
    address is recorded, else `422 DELIVERY_METHOD_UNAVAILABLE`. Amount
    is the recorded `pickup_amount` or null (not-final total; pickup is
    never assumed free); an explicit recorded `0.00` is
    `shipping_status: "free_confirmed"` with a final total.
- Selection is **recorded, not charged**: confirm creates no payment
  intent and `payment_status` stays `unpaid`. Intent creation remains
  `POST /orders/{publicId}/payments` and is still refused with
  `422 PAYMENT_AMOUNT_NOT_FINAL` while the total is not final (unknown
  delivery or pickup amount). No client endpoint can mark anything paid;
  status transitions remain admin-only (or the future signed callback).
- The selection is bound into the confirm idempotency payload hash:
  same scoped key + same payload (selection included) replays the
  original order (`X-Idempotency-Replayed: true`), even if the method
  was disabled after the order; same key + a different selection →
  `409 IDEMPOTENCY_KEY_REUSED`. Orders confirmed before this slice still
  replay on an identical no-selection retry (legacy hash path).
- Order payloads already expose `payment_method` / `delivery_method`;
  they now carry the recorded selection instead of always null. Unknown
  pickup amounts use pickup-specific not-final copy in order/quote/
  WhatsApp text; the WhatsApp summary labels the fulfilment line
  «الاستلام» for pickup orders (null keeps the legacy «الشحن» wording).

## Quote with a fulfilment method

`POST /carts/{publicId}/quote` gains optional `delivery_method`
(`delivery|pickup`):

- Omitted/null: legacy delivery-computed quote; response
  `delivery_method: null` (no choice claimed).
- `delivery`: as before, `delivery_method: "delivery"`.
- `pickup`: `shipping_amount`/`shipping_status` come from the recorded
  pickup settings (null + `pending_confirmation` while the amount is
  unrecorded; `0.00` + `free_confirmed` only when explicitly recorded).
  Pickup unavailable → `422 DELIVERY_METHOD_UNAVAILABLE` at quote time,
  never a silent delivery quote instead.
- The quote `fingerprint` now binds the effective delivery method +
  shipping status as well as the amount, so a pickup quote cannot
  confirm as delivery (or vice versa) even when amounts coincide; a
  mismatch refreshes via the existing `409 PRICE_CHANGED` with the new
  quote. Outstanding pre-slice fingerprints stop matching and refresh
  the same way. Confirm recomputes the quote with the selected method,
  so the fingerprint covers the exact amount the customer saw.

## Payment idempotency keys are provider-scoped

Migration `..._000013_...` replaces the global unique on
`payments.idempotency_key` with a composite unique on
`(provider, idempotency_key)` — the same scoping already used for
`payments.provider_reference` and `payment_events`. Rationale: each
provider/client integration generates keys independently, so the same
key string under a different provider is a different key and must not
collide. The scope is deliberately not order-scoped: within one
provider, key reuse for a different order is a different payload and
must keep conflicting.

`POST /orders/{publicId}/payments` semantics, updated:

- Same provider + same key + same order/method → original payment
  (`200`), no duplicate.
- Same provider + same key + different order → `409
  IDEMPOTENCY_KEY_REUSED`, never the other order's payment.
- Same key under a different provider/method → separate intent
  (`201`), no collision. (This changes the commerce slice's behaviour,
  where a different method with the same key conflicted.)
- Concurrent creates with the same (provider, key) resolve to the
  winner's payment (or the same 409 on payload mismatch) instead of a
  raw unique-violation error, mirroring checkout confirm.
- Rollback note: `migrate:rollback` past 000013 restores the global
  unique and fails loudly if the same key was meanwhile used under two
  providers; resolve those payments by hand first. The migration never
  deletes or merges payment rows.

## Not in this slice

Customer/admin accounts (next, per direction), real payment gateway +
provider choice, auto-creating a payment intent at confirm, requiring a
method selection at the API level, frontend rendering. All wait on
client inputs or their own slices; nothing above fakes them.
