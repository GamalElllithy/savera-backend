# Worlds API (in-package copy)

Worlds slice (Brand seq 901): worlds as a managed editorial entity.
Full delivery report: `WORLDS-SLICE-DELIVERY.md` at the package root.
Defined, not run — no PHP in the authoring environment.

- A world is editorial discovery (slug, title EN/AR — **both titles
  are mandatory to publish in v1; there is no Arabic-only or
  English-only world and no cross-language title fallback** — editorial
  description, hero image with source/licence documentation and alt
  text in both languages, sort_order, status draft/published) with
  products curated into it by hand in manual pivot order
  (`world_product.sort_order`, id as final tiebreaker after
  sort_order; the worlds index likewise orders by `sort_order`, then
  `id`).
- Slug uniqueness holds among active worlds only, enforced by a
  unique index on the generated column
  `slug_active = IF(deleted_at IS NULL, slug, NULL)`: a soft-deleted
  world's slug may be reused (two soft-deleted rows may share one —
  both `slug_active` values are NULL), two active worlds can never
  share one, and a duplicate surfaces as a readable editor error, not
  a raw DB error. **That guarantee is a DB constraint on MySQL 8
  (production + CI), not merely an app-level check. If the host ever
  moves to SQLite, the `CASE WHEN deleted_at IS NULL THEN slug ELSE
  NULL END` variant in migration `000015` is what must ship there —
  SQLite has no `IF()`.** A plain non-unique index on `slug` sits
  beside the unique `slug_active` for slug lookups; it does not
  weaken the constraint.
- Worlds are NOT collections. Collections stay the commercial
  grouping/offers surface (`/collections`, own table/pivot); the two
  meanings are never merged and neither relation implies the other.
- `fragrance_family` stays a pending product field: no world, filter,
  navigation, or claim is derived from it in this slice.
- `GET /api/v1/worlds`, `GET /api/v1/worlds/{slug}` (public, throttled
  60/min like journal). Only publicly visible worlds are served:
  published AND both titles present AND hero image documented
  (url + source + licence) with alt text in both languages AND at
  least one active product. Draft, empty, undocumented, and missing
  worlds are the same `404 {error:{code:"NOT_FOUND",message_ar,details}}`.
- **Editorial preview: the public 404 covers draft, empty, and
  undocumented worlds alike, and there is no pre-publish preview in
  v1; an admin preview button comes with the admin slice, not here.**
  An empty catalogue is `200` with `data: []` — worlds ship empty and no
  product assignment is seeded or invented.
- Show payload: exact-locale `title` (no fallback; both titles are
  mandatory) and localized `description` (+ `*_ar`/`*_en`),
  `hero_image_url`, `hero_image_source`, `hero_image_licence` (exposed
  so the frontend can render any required credit), exact-locale
  `hero_image_alt` (+ `hero_image_alt_ar`/`hero_image_alt_en`, each
  max 200 chars — enforced in `WorldRequest` validation and the
  Filament admin),
  `products_count`
  (active only), and `products[]` in curated pivot order (active only,
  standard ProductResource).
- Publishing gate: an empty world (no active products), one missing
  either title, one whose hero source/licence is undocumented, or one
  missing hero alt text in either language cannot be published —
  enforced in
  the model (`World::publish()` + saving hook), in `WorldRequest`
  validation, and in the Filament admin; the public scope re-checks on
  every read, so a published world that loses its last active product
  disappears from the listing without a status change.
- Writes: no public route. Admin-only via Filament `WorldResource`
  (+ curated-products relation manager); `WorldRequest` carries the
  admin-only validation rules for any future write endpoint. The
  admin table has a "visible to public now" column computed in the
  table query itself (`World::scopeWithVisibleToPublicNow()`, an
  `IN` subquery reusing the same `publiclyVisible()` scope verbatim —
  same semantics, no drift, no query per row), so a published world
  that auto-hides is not silent to the editor.
- Locale: same `LocaleResolver` chain as collections/journal
  (`?locale=` > `X-Locale` > `Accept-Language` > `ar`); responses echo
  `locale`.
