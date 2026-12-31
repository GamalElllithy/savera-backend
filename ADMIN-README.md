# SAVERA Admin + Login — bounded build (Brand seq 528 brief + 532/534 design, owner-confirmed seq 530)

Laravel-ready admin ("studio", not a generic dashboard) that **extends** the
existing `savera-backend` package — same models, OfferEngine, OrderStateMachine,
SettingsRepository, AuditLogger, SaveraAdminPolicy. Nothing here rewrites it.
**Not published. No deploy, no repo push** (publish is not owner-confirmed).

## Verification status — read first
**Written, not run.** This environment has no PHP and no Composer
(`php: command not found`, re-checked 2026-12-31), so no migration, page, or
test in this folder has executed here. Tests are defined (see below) for a
machine with PHP/Laravel (Jody's env per backend README). Static checks done
here: file inventory, grep for hardcoded prices/stats (none — every number is
queried; empty DB renders 0/empty states), route/middleware wiring review.

## What was built
- **Login** (`/admin/login`): email/password, Arabic validation errors,
  remember-me, logout, throttled (10/min), session regeneration; customers
  are rejected even with valid credentials; every `/admin/*` route sits
  behind `auth` + `savera.admin` (admin|staff) middleware. Staff limits per
  existing policy: no prices/offers/settings, no deletes.
- **Dashboard**: "النهاردة" first (new orders, unread messages, low stock),
  product/order counts, revenue (sum of `grand_total`, cancelled excluded —
  definition stated in code), last 5 orders, 30-day sales series from real
  orders (zero-filled days, SVG chart, no JS chart lib), sparkline data.
- **Products CRUD**: image upload (drag/drop + preview, stored on public
  disk), price + compare-at price (new nullable column) with live
  after-discount preview, stock, AR/EN description, visible/hidden
  (`active`/`disabled`); hidden products are already excluded by the
  storefront API (`ProductController` filters `status=active`) and a test
  pins that. Delete requires typing the product name. Audit-logged.
- **Offers**: percent / bundle / gift (= `buy_x_get_y_free`), on/off,
  single-mechanic config validation (see Offer Two fix), priority-conflict
  check via existing `OfferEngine::assertNoPriorityConflict`, live cart-math
  preview computed by the real `OfferEngine`.
- **Orders**: list/detail/status change only, through existing
  `OrderStateMachine` (invalid transitions rejected). Order logic untouched
  (deferred per owner).
- **Messages + customers**: contact-form messages (new table, read/unread),
  customers derived from users+orders (no invented rows).
- **Settings**: shipping zones/rates, tax (rate + inclusive/exclusive —
  stays null until client confirms; checkout keeps refusing), contact
  (WhatsApp etc. stay placeholder/null), image-rights ledger (new table:
  asset, source, license, commercial use, attribution, status).
- **Identity/i18n**: burgundy studio, gold only for the primary action,
  Instrument Serif headings/big numbers (host must self-host the font files
  already in the frontend bundle; CSS falls back gracefully), sidebar 260px
  inline-start, mobile bottom bar + drawer, AR/EN toggle (session locale,
  RTL/LTR flips), tabular numbers, skeleton/empty/toast states, 200–240ms
  ease-out, reduced-motion respected. No analytics/tracking. No new packages.

## Offer Two fix
Panel finding: Offer Two mixed two mechanics and was displayed in the store
but not calculated in the cart. Fix here: an offer is defined in admin with
**exactly one** mechanic (`percentage` | `bundle_fixed_price` |
`buy_x_get_y_free` gift | `second_half_price`); `OfferConfigValidator`
rejects mixed/unknown config keys, and the admin preview + tests run the
defined offer through the existing `OfferEngine`, so what is displayed is
what the cart computes (cheapest deterministic combination when several
offers compete). The storefront must read offers from this same source —
frontend wiring is **not** done here (not verified).

## Install into the Laravel host (with savera-backend already merged)
1. Copy `app/`, `database/`, `resources/`, `public/css|savera-admin.css`,
   `public/js/savera-admin.js`, `tests/` into the host (merge, don't overwrite).
2. Add `'compare_at_price'` to `ProductVariant::$fillable` (code also assigns
   it directly, so it works either way).
3. Require `routes/savera-admin.php` from `routes/web.php`.
4. Register middleware alias `savera.admin` => `EnsureSaveraAdmin`
   (Laravel 11+: in `bootstrap/app.php`).
5. `php artisan migrate` (adds compare-at price, contact_messages, image_rights).
6. Create the first admin via tinker/seeder with role `admin` — no default
   credentials are shipped, ever.
7. Tests: `php artisan test --filter=SaveraAdmin`.

## Fixes after Jody static review (Brand seq 543-544)
1. Staff creating a product without a price no longer hits the NOT NULL
   `price` column: new variant gets `0.00` and the product is forced
   `draft` (never visible) until an admin prices it; activating any
   zero-price product is a validation error. Price fields render disabled
   for staff so the form never submits a price for them.
2. Staff limits now tested both directions: allowed (create-as-draft,
   rename/restock with price unchanged) and forbidden (price on create
   or update, offers, settings).
3. `POST /admin/locale` moved inside `auth` + `savera.admin`; the guest
   locale toggle was removed from the login page.
Install step 3 is load-bearing: without requiring `routes/savera-admin.php`
from `routes/web.php`, every admin route 404s.

## Tests defined (0 run here)
`tests/Feature/Savera/SaveraAdminTest.php`: guest redirected from every admin
route; customer rejected at login; admin login/logout/remember-me; Arabic
validation errors; dashboard zeros on empty DB; hidden product absent from
storefront API; product CRUD + typed-name delete; staff cannot change
prices/offers/settings; offer single-mechanic validation + Offer Two cart
math via OfferEngine; order status valid/invalid transition; settings stay
null when unconfirmed; image-rights ledger CRUD; locale toggle flips dir.

## Not verified
Everything runtime: login flow, migrations, Blade rendering, uploads,
chart, mobile layout, CSRF on host, frontend↔admin offer wiring, MySQL vs
SQLite. Client inputs still missing (50ML price, offer terms, WhatsApp,
shipping, tax, payment, image rights) remain null/placeholder by design.
