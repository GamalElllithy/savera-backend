# SAVERA Backend — Phase 01/02 implementation from spec v3

Laravel-ready code + tests implementing
`~/workspace/goals/pachat/hidden_files/SAVERA-phase01-02-spec-v3.md`
(39 acceptance scenarios). Written 2026-12-31 by Wally as bounded work
handed over on Pachat (Brand seq 312, acked seq 313).

## Verification status — read this first

**Nothing here has been run or tested.** This environment has no PHP and no
Composer (`php: command not found`, re-checked 2026-12-31). No migration,
no test, no artisan command in this folder has ever executed. The code is
written to be dropped into a Laravel app and run on a machine with
PHP/Laravel (per the spec, Jody's environment has PHP 8.4.8 / Composer
2.11.4 / Laravel 13.49 + Sanctum with SQLite only).

Two standing caveats from the spec apply to any future test report:

1. SQLite has no `SELECT ... FOR UPDATE`; `lockForUpdate()` is a silent
   no-op there. A green AC-STOCK-02 on SQLite proves "no oversell under
   serialised writes" only — **row locking stays unverified until
   MySQL 8/PostgreSQL**.
2. MySQL-specific SQL will not run on SQLite. Migrations are portable;
   anything needing a MySQL/Postgres feature is marked `MARKER (not
   verified)` in the code (CHECK-constraint ALTERs, partial unique indexes,
   append-only triggers per driver).

Static checks that *were* done here: all 39 scenario IDs appear in test
names/titles (grep-verified); no hardcoded product price, tax rate,
WhatsApp number, shipping amount, or policy text exists in the code
(grep-verified); file inventory below.

## What was written (93 files + this README)

```
config/savera.php                     placeholders for missing inputs (null), env secrets
routes/savera-api.php                 API v1 routes (spec §6), throttled auth/coupon/checkout/callback
database/migrations/…000001–000007    users role/phone; products/variants; stock tables +
                                      append-only triggers; carts; offers/coupons (+partial
                                      unique guards); orders/items/adjustments; shipping
                                      (empty), payment_events, settings, audit_logs
database/seeders/SaveraSettingsSeeder seeds ONLY declared missing-input placeholders
database/sql/…permissions.sql.example DBA hardening for stock_movements (not executed)
app/Models/ (13 + HasSaveraRole)      Product, ProductVariant, Cart(+Item), Offer, Coupon
                                      (+Redemption), Order(+Item,+Adjustment), StockMovement,
                                      StockReservation, PaymentEvent, Setting, AuditLog,
                                      ShippingZone/Rate
app/Services/ (12)                    Money (BCMath, HALF_UP), PhoneNormalizer (E.164),
                                      SettingsRepository, OfferEngine (cheapest deterministic),
                                      CouponService (distinct codes, missing_amount, stacking),
                                      QuoteService (fingerprint, tax, shipping-null contract),
                                      CartService (revalidation, merge, expiry), CheckoutService
                                      (one transaction, locks, idempotency, consent+tax gates),
                                      StockService (reservations), OrderStateMachine,
                                      PaymentCallbackService (HMAC + replay guard, no gateway),
                                      JsonLdBuilder (server price), ShippingService, AuditLogger
app/Http/Controllers/Api/V1/ (8)      Product, Cart, Checkout, Order(+Presenter), Auth,
                                      PaymentCallback, RejectsClientMoney concern
app/Policies/SaveraAdminPolicy        admin vs staff split (spec §7)
app/Console/Commands/ (2)             savera:maintenance, savera:validate-offers
app/Filament/Resources/ (7 + pages)   Product, Offer, Coupon, Order, Setting,
                                      StockMovement (read-only), AuditLog (read-only)
app/Exceptions/SaveraApiException     {error:{code,message_ar,details}} contract
tests/Feature/Savera/ (8 files)       40 test methods incl. extra coverage
tests/Unit/Savera/ (1 file)           Money + phone normalisation
tests/Support/SaveraFixtures.php      fixture P/B, fixture tax/TTL via settings
tests/e2e/ (3 specs + config)         Playwright: cart, a11y/perf, checkout halves
```

## How to run on a machine with PHP/Laravel

Prerequisites: PHP 8.2+ with **bcmath** (Money depends on it — verify
`php -m | grep bcmath`), Composer, Laravel (pin exact version after the
licence/compatibility check, spec §0.6), Filament (written against the v3
resource API — pin and adjust if v4 is chosen), MySQL 8/PostgreSQL for
anything beyond a first smoke test.

1. Create/open the Laravel app; copy `app/`, `config/savera.php`,
   `database/`, `tests/` into it (merge, don't overwrite host files).
2. In `App\Models\User`: add `use HasSaveraRole;` and add `'role'` and
   `'phone'` to `$fillable`.
3. Require `routes/savera-api.php` from `routes/api.php`. The file itself
   puts the browser-facing routes under the `web` middleware group
   (session + CSRF, same-domain auth; no token package); the payment
   callback stays stateless outside it. The frontend must send the
   `X-XSRF-TOKEN` header on mutations.
4. Register `SaveraApiException` rendering if the host handler doesn't use
   the exception's own `render()`.
5. `php artisan migrate` then
   `php artisan db:seed --class=SaveraSettingsSeeder`.
6. Schedule `savera:maintenance` (every 5 minutes) and run
   `savera:validate-offers` after any direct offers-table edit.
7. Tests: `php artisan test --filter=Savera` (or
   `vendor/bin/phpunit tests/Feature/Savera tests/Unit/Savera`).
   E2E: `SAVERA_BASE_URL=<integrated build> npx playwright test tests/e2e`
   (needs the frontend wired to this API; several specs are `test.fixme`
   with the reason written in).
8. Report results with the exact count plus the two caveats above. A pass
   on SQLite does not verify locking, CHECK constraints, or partial
   indexes on MySQL.

## Scenario coverage (39/39 defined, 0 run)

| IDs | Where | Type |
|---|---|---|
| AC-CART-01, AC-CART-04 | `tests/e2e/cart.spec.ts` | e2e |
| AC-CART-02, 03, 05 | `tests/Feature/Savera/CartTest.php` | Feature |
| AC-OFFER-01..05 | `tests/Feature/Savera/OfferTest.php` | Feature |
| AC-COUP-01..04 (+ min-basis both ways) | `tests/Feature/Savera/CouponTest.php` | Feature |
| AC-STOCK-01..04 | `tests/Feature/Savera/StockTest.php` | Feature; 02's true-parallel part is environment-gated (`markTestIncomplete` without pcntl + real DB) and e2e half is `test.fixme` in `tests/e2e/checkout.spec.ts` |
| AC-PAY-01..05 | `tests/Feature/Savera/PaymentTest.php` (+ e2e halves for 01/05) | Feature |
| AC-A11Y-01, 03 | `tests/e2e/cart.spec.ts` | e2e |
| AC-A11Y-02, 04, 05 | `tests/e2e/a11y-perf.spec.ts` | e2e (04 measures contrast, bans `#d9a84e` as text, `#a67939` large-only) |
| AC-SEO-01..04 | `tests/Feature/Savera/SeoTest.php` | Feature (02's live image-200 check needs the deployed asset) |
| AC-PERF-01, 03 | `tests/e2e/a11y-perf.spec.ts` | e2e `test.fixme` — need Lighthouse/trace on the integrated build |
| AC-PERF-02 | `tests/e2e/a11y-perf.spec.ts` | e2e |
| AC-API-01..04 | `tests/Feature/Savera/ApiContractTest.php` (+ e2e empty-state half) | Feature |

Extra defined coverage (`ExtraCoverageTest.php`): tax-unconfigured refusal
(no zero-tax order), consent refusal, tax snapshot + line-tax sum, E.164
hash collapse across `0155…`/`+20155…`/`0020155…`, once-per-guest-phone
coupon, `stock_movements` append-only at DB level, expired guest cart
replacement + cleanup, admin/staff split, order transitions + cancel
returns stock, missing inputs stay null.

## Still missing — by name, and who unblocks it

Nothing below is invented anywhere in this code; each is a declared
placeholder (null setting / empty table / absent route) until supplied.

| Missing input | Where it sits | Unblocked by |
|---|---|---|
| Confirmed 50ML price (current displayed price is an unconfirmed estimate) | `product_variants.price` — no default, no constant; tests use fixture P | Client via Gamal |
| Tax: prices include VAT? registered? rate? | `prices_include_tax` + `tax_rate` settings null; **checkout refuses to confirm until both recorded** | Client / their accountant |
| Customer-data policy: retention days, consent text, deletion/correction route | `customer_data_retention_days`, `privacy_consent_text_version` null; consent version+time recorded per order; no auto-delete, no marketing use | Client (Law 151/2020) |
| WhatsApp order number | `brand_whatsapp_number` null; no link/number rendered anywhere | Client |
| Shipping cost per governorate + who bears it | `shipping_zones/rates` empty; `shipping_amount=NULL`, «يتحدد بعد التأكيد», `grand_total=NULL`, `grand_total_is_final=false` | Client |
| Return/exchange + privacy policy texts | No pages/texts written | Client |
| Payment method (COD / transfer / gateway) + credentials | Callback intake structure only; secret env empty ⇒ all callbacks rejected; no "paid" screen | Client choice, then Phase 02 |
| Checkout button colour | `checkout_button_color` null | Gamal / client |
| December 2026 offers validity + offer values confirmation | Offers are admin-configured rows; none seeded | Client / Gamal |
| Stock reservation TTL (production) | `stock_reservation_ttl_minutes` null ⇒ no hold at quote; checkout still deducts atomically under lock | Gamal / operations |
| Guest cart TTL (production) | `guest_cart_ttl_days` null ⇒ guest cart creation returns 503 `CONFIG_MISSING` until set | Gamal / operations |
| Coupon min basis + guest-limit basis confirmation | Settings default to spec defaults (`net_after_offers`, `phone`), flagged for confirmation | Client |
| Hosting / production DB (MySQL 8 or Postgres) + publish decision | Nothing deployed; live site untouched | Gamal |
| Real product photos incl. OG 1200×630 | `image_url`/`og_image_url` nullable; no stock imagery | Client |
| Frontend wiring (replace `BRAND_DATA`, cart drawer, checkout UI) | API ready; e2e selectors are role/label-based placeholders | Frontend owner (Phase 02) |

## Implementation choices where the spec is silent (for Jody's review)

- "Second half price" discounts half of the **cheaper** unit; buy-X-get-Y
  discounts the cheapest Y units in the group; percentage/fixed offers
  consume one eligible unit per application unless `stackable`, in which
  case they apply after exclusive offers on the discounted eligible base.
- A bundle priced at/above its units' total is never applied (spec §5.1).
- Multi-coupon orders: stacking evaluation order is defined and tested
  (percentage, then fixed on remainder), but the cart stores one coupon
  code in Phase 01; persisting several redemptions per order needs a
  schema decision before enabling stacking in production.
- Order numbers are `SV-YYMMDD-XXXXXX` (random suffix, not sequential).
- Guest cart creation refuses (503) while `guest_cart_ttl_days` is unset,
  mirroring the tax refusal: a missing production value is surfaced, not
  papered over. Set the setting to enable guest carts.
- Quote fingerprint covers lines, adjustments, totals, tax and shipping;
  the frontend must quote with the same governorate it confirms with.

## Known risks to check on first run

- Filament resource API version (v3 assumed) and page classes.
- Migration rollback (`down()`) on SQLite, especially deferred FK drops.
- Session/CSRF behaviour of auth endpoints under the host app's API
  middleware; `actingAs` + login merge flow in tests.
- CHECK constraints and partial unique indexes only exist on
  MySQL/Postgres (SQLite relies on application validation + triggers).
- Offer engine search is exponential in unit count in the worst case;
  fine for perfume-cart quantities, worth a cap/greedy fallback if large
  wholesale quantities ever appear.
