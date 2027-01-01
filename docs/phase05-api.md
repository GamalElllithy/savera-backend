# PHASE 05 foundation API (in-package copy)

Full contract table lives in the delivery report
(`SAVERA-phase05-foundation-delivery.md` next to the package). Summary:

- Locale: `?locale=ar|en` > `X-Locale` header > `Accept-Language` > `ar`.
  Explicit unsupported locale = 422 `INVALID_LOCALE`. Responses echo `locale`.
- `GET /api/v1/collections`, `GET /api/v1/collections/{slug}` (public, active only)
- `GET /api/v1/search` (public; q, collection, availability, min_price,
  max_price, sort, per_page, page) — empty = `data: []`, no suggestions
- `GET/POST /api/v1/account/addresses`, `GET/PATCH/DELETE
  /api/v1/account/addresses/{id}`, `POST /api/v1/account/addresses/{id}/default`
  (session auth + CSRF; owner-scoped; other owner's id = 404)
- `GET/POST /api/v1/account/wishlist`, `DELETE /api/v1/account/wishlist/{id}`
  (session auth + CSRF; add is idempotent 201/200)
- Guest on any `/account/*` route: always `401` JSON
  `{error:{code:"UNAUTHENTICATED",message_ar,details:[]}}`, whatever
  the `Accept` header (`RequireAccountAuthentication` middleware; no
  redirect to a login page, no named `login` route required).
- Product payloads add `locale`, `name`, `description`, `notes`,
  `description_en`, `collections[]`; legacy `name_ar/name_en/...` unchanged.
- Order detail adds `status_history[]` (empty for pre-PHASE-05 orders).
- Collection writes: no public route; PHASE 08 Blade admin reuses
  `CollectionRequest` (admin-only authorize).
