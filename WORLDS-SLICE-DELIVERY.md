# Worlds slice — delivery (Brand seq 901, lily; pre-landing fixes seq 909/911; bounded additions seq 921 + 932)

Bounded implementation slice: **worlds as a managed entity** for the
SAVERA/new-brand backend, per lily's binding spec on Pachat (Brand
seq 901). Built in `savera-worlds-slice/`, a copy of the local
`savera-backend-accounts/` tree. The original tree was not modified
(sha256 manifest of all 198 files identical before/after; `diff -rq`
shows only the 16 files below plus this delivery doc).

**Verification status — read first: defined, not run.** There is no PHP
in this environment (`php: command not found`, re-checked this run), so
no migration, test, or artisan command in this slice has executed.
Nothing here is claimed to pass. Static checks actually done:
`diff -rq` against the source tree (only the listed files differ),
brace/paren/bracket balance on every touched PHP file, grep for
analytics/tracking (none), grep for seed/insert in the migration
(none), and `fragrance_family` appears in new code only in a docblock
stating it is not read. Landing order: **land → CI green on the landed
tree → Jody independent run.** No gate claim before that sequence.

## Pre-landing fixes (Brand seq 909 + 911, lily, from Jody review 908/910)

Applied in `savera-finder-no-family-filter/` (the successor tree
containing both this slice and the finder no-family-filter slice, so
the slices do not diverge); `savera-worlds-slice/` and
`savera-backend-accounts/` were not modified. Migration `000015` was
edited in place (still pre-landing). All six, defined not run:

1. **Both titles mandatory**: EN and AR titles are required in the
   publish gate (write side: `publish()`/saving hook/`WorldRequest`/
   Filament, reason `titles_incomplete`) and re-checked in
   `scopePubliclyVisible()`. Title reads are exact-locale — no
   fallback surfaces one language in place of the other. Drafts may
   still be incomplete.
2. **Soft delete + slug**: generated column
   `slug_active = IF(deleted_at IS NULL, slug, NULL)` (MySQL;
   equivalent `CASE` on SQLite/PostgreSQL, which have no `IF()`) with
   a unique index; plain `slug` is no longer unique. A duplicate
   active slug fails by that DB constraint and is converted to a
   readable editor validation error (`World::save()`), with
   active-only unique pre-checks in `WorldRequest` and Filament.
   Two defined tests: create slug x → soft delete → create x again
   succeeds; two active same slug → second refused (readable error
   via the model, `QueryException` via raw DB insert).
3. **Admin "visible to public now" column** (`visible_to_public_now`,
   ظاهر للجمهور الآن) computed via `World::isVisibleToPublicNow()`,
   which queries the same `publiclyVisible()` scope — a published
   world auto-hiding is not silent to the editor.
4. **Id tiebreaker**: worlds index `sort_order, id`; product pivot
   `world_product.sort_order, products.sort_order, products.id`;
   product→worlds `world_product.sort_order, worlds.id`. Defined
   tie tests for index and pivot.
5. **Hero alt text EN/AR** (`hero_image_alt_ar/en`, same migration):
   publish condition in write gate (reason `hero_image_alt_missing`)
   and read scope; served as exact-locale `hero_image_alt` plus both
   raw fields.
6. **Editorial preview**: explicit line in `docs/worlds-api.md` —
   the public 404 covers draft/empty/undocumented and there is no
   pre-publish preview in v1; the admin preview button comes with
   the admin slice, not here. Defined test: `?preview=1` on a draft
   still 404s.

Brand name still PENDING; no client inputs invented; no
analytics/tracking; `fragrance_family` stays retired from the finder
and pending internally, unread by worlds code.

## Bounded pre-landing additions (Brand seq 921, lily, from Jody re-review 920)

Applied in this same combined tree; migration `000015` edited in
place (still pre-landing). All five, defined not run (no PHP here):

1. **Plain non-unique index on `worlds.slug`** beside the unique
   index on generated `slug_active` — slug lookups stay indexed
   without weakening active-only uniqueness.
2. **Admin "visible to public now" computed in the table query**:
   `World::scopeWithVisibleToPublicNow()` selects
   `worlds.id IN (select worlds.id ... publiclyVisible())`,
   reusing `scopePubliclyVisible()` verbatim as the subquery (same
   semantics by construction, no drift); `WorldResource::table()`
   applies it via `modifyQueryUsing` and the column only reads the
   selected `visible_to_public_now` attribute (boolean cast) — no
   query per row. `isVisibleToPublicNow()` remains for
   single-record checks only. The defined scope test now also
   asserts the query-computed value agrees with the single-record
   method for draft / published / auto-hidden worlds.
3. **Additional defined test** (27 total, was 26): two soft-deleted
   rows with the same slug coexist, both `slug_active` NULL, and a
   third active world may then take the slug.
4. **Hero alt text max 200 chars per language**: `max:200` in
   `WorldRequest` and `maxLength(200)` (+ helper text) in the
   Filament admin, each language independently; column storage
   stays 500. Defined assertions in the existing request-rules test
   (201 fails / 200 passes per language, Arabic counted in
   characters not bytes).
5. **Explicit documentation in code/docs** (migration docblock +
   inline, `World` model, `docs/worlds-api.md` — not only here):
   the `slug_active` guarantee is a DB constraint on MySQL 8
   (production + CI); the `CASE` variant in migration `000015` is
   what must ship if the host ever moves to SQLite (no `IF()`).

No shared finder file changed, so `FINDER-NO-FAMILY-FILTER-DELIVERY.md`
is untouched. The worlds six fixes, the three-field finder
retirement, and `meta.ignored_params` stay intact (static grep +
unchanged hashes for shared files, e.g. `Product.php`).

## Pre-landing addition (Brand seq 932, lily, after Jody seq 931)

One defined test added in this combined tree, defined not run
(no PHP here): `test_public_worlds_pagination_total_counts_only_visible_worlds`
in `tests/Feature/Savera/WorldsTest.php` (**28 tests total, was 27**).
It builds 5 worlds — 3 publicly visible, 1 complete draft, 1 empty
world forced to `published` outside the model — then paginates
`World::query()->publiclyVisible()->withVisibleToPublicNow()
->orderBy('sort_order')->orderBy('id')->paginate(10)` and asserts
`total = 3`, `last_page = 1`, exactly the 3 visible slugs in order,
and `visible_to_public_now` true on every returned row. That pins
that the public-scope subqueries (`whereHas('activeProducts')` and
the `withVisibleToPublicNow()` IN-subquery) plus pagination count
only publicly visible worlds; hidden rows do not inflate the total.
No worlds production code changed in seq 932 — only this test (and
its class-docblock line) plus this delivery doc; the other two
seq 932 items are finder-side (see
`FINDER-NO-FAMILY-FILTER-DELIVERY.md`).

> **Update (finder retirement expansion, Brand seq 916):** the shared
> `app/Models/Product.php` changed again after this delivery — only the
> `scopeIntensity()` / `scopeWithOccasionTags()` finder scopes were
> removed (intensity + occasion_tags retired from public filtering by
> the same rule as fragrance_family; see
> `FINDER-NO-FAMILY-FILTER-DELIVERY.md`). No worlds behaviour changed:
> `worlds()` ordering (incl. the `worlds.id` tiebreaker), all six
> pre-landing fixes, and every worlds file are byte-identical. The
> `Product.php` row below carries the new size/sha256. Defined, not run.

## What was built

- **Migration** `2027_01_01_000015_create_worlds` (next free number
  after `000014`): `worlds` (plain non-unique index on `slug`; slug
  unique among active worlds via generated `slug_active` — a DB
  constraint on MySQL 8, production + CI, with the `CASE` variant
  documented as what must ship on SQLite, `title_ar` required / `title_en` nullable
  for drafts with both mandatory to publish, editorial
  `description_ar/en`,
  `hero_image_url` + `hero_image_source` + `hero_image_licence`
  documentation fields + `hero_image_alt_ar/en`, `status`
  draft|published default draft,
  `sort_order`, soft deletes, status/sort index, CHECK constraint on
  MySQL/PostgreSQL per existing convention) and `world_product` pivot
  (unique pair, manual curated `sort_order`, cascade deletes) mirroring
  `collection_product`. **No seed data, no product assignment.**
- **Model** `App\Models\World`: `products()` / `activeProducts()`
  (pivot order → product sort_order → id), `localized()` title/
  description fallback (Collection/Journal pattern), and the
  publishability gate in two layers:
  1. *Write side* — `publish()` and a `saving` hook refuse the
     transition to `published` (and refuse stripping a gate field —
     title, hero documentation, hero alt — from a published world)
     while the world is empty, missing either title, its hero
     source/licence is undocumented, or hero alt text is missing in
     either language, throwing
     `DomainException` with reason codes `empty` /
     `hero_image_undocumented` / `titles_incomplete` /
     `hero_image_alt_missing`. Creating directly as published is
     always refused (no products can be curated before the record
     exists): save draft → curate → publish.
  2. *Read side* — `scopePubliclyVisible()` re-checks published +
     both titles + documented hero + hero alt both languages (TRIM,
     so whitespace-only counts as missing) +
     at least one active product on every public query, so a row
     forced to `published` outside the model stays hidden, and a
     published world losing its last active product disappears from
     the listing without a status change.
  "Empty" counts **active** products only: a world holding only
  draft/disabled products would render as an empty public page.
- **Product relation**: `Product::worlds()` added (manual curation,
  independent of `collections()`; not exposed in the public product
  payload in this slice).
- **Public API** (existing envelope, `SaveraApiException` NOT_FOUND,
  `LocaleResolver`): `GET /api/v1/worlds` and
  `GET /api/v1/worlds/{slug}`, throttled 60/min like journal. Only
  publicly visible worlds; draft/empty/undocumented/missing are the
  same 404; empty catalogue is `200 data: []`. Show returns curated
  active products via the unchanged `ProductResource`, plus
  `hero_image_source`/`hero_image_licence` so the frontend can render
  any required credit. No public write route.
- **Admin** (existing Filament pattern, so CRUD is included):
  `WorldResource` (Arabic labels like `JournalCategoryResource`, hero
  fields required when status=published, hero alt capped at 200 chars
  per language, table shows active-product count + documented-hero
  flag + query-computed visible-to-public-now), List/Create/Edit pages with a
  `GuardsWorldPublishing` trait turning the gate into a readable form
  error, and `ProductsRelationManager` for manual attach/detach with
  pivot `sort_order` at attach time. New
  `SaveraAdminPolicy::manageWorlds()` (admin-only, editorial like
  journal). `WorldRequest` carries admin-only validation for any
  future write endpoint, including the publish gate and curated
  `{product_id, sort_order}` pairs.
- **Tests** `tests/Feature/Savera/WorldsTest.php` — 28 tests, defined
  not run: nothing seeded/assigned; draft hidden (index + show);
  published+documented+non-empty listed/shown; empty unpublishable
  (incl. only-inactive-products counts as empty, create-as-published
  refused); empty forced-published hidden; undocumented hero
  unpublishable (url/source/licence missing, empty, whitespace) and
  forced-published hidden; stripping hero docs from a published world
  refused; published world hides when last active product is detached
  or disabled; curated pivot order respected incl. re-curation and
  inactive exclusion; index sort_order; both titles mandatory with
  no cross-language fallback; hero alt both languages mandatory;
  stripping title/alt refused; slug reuse after soft delete; two
  soft-deleted rows with the same slug coexist (both `slug_active`
  NULL); duplicate active slug refused by DB constraint readably;
  visible-to-public-now from the public scope and computed in the
  listing query; pagination over the public scope counts only
  visible worlds (3 visible of 5 → total 3, last_page 1, seq 932);
  hero alt max 200 chars per language; no pre-publish
  preview; index and pivot id tiebreakers;
  collections untouched (rows, pivot, payload, separate listings);
  `fragrance_family` creates no world/claim; `WorldRequest` rules +
  publish gate (incl. titles/alt, soft-deleted slug reuse) +
  admin-only authorize (staff refused).
- **Docs** `docs/worlds-api.md` summary, mirroring `phase05-api.md`.

## Spec compliance notes

- Collections stay commercial grouping/offers; worlds are editorial
  discovery; separate tables, pivots, endpoints, admin resources.
- `fragrance_family` untouched and unread by new code. **Flag for
  lily/Jody:** the pre-existing `FragranceFamily` enum docblock and
  finder-fields slice already describe/use the field for finder
  filtering ("which world filters on this field"). That predates this
  slice and was not changed here; if "pending, no navigation/claims"
  also retires that finder usage, it needs its own decision/slice.
- Brand name pending, prices/client inputs unconfirmed: nothing
  invented — no world names, no assignments, no prices, no licence
  text. Test fixtures are labelled fixture/test-only.
- No analytics/tracking anywhere in the slice; no API keys involved.
- Hero documentation is free text (source + licence incl. required
  credit), deliberately not a fixed vocabulary — a fixed list would
  fake documentation. `hero_image_alt_ar/en` added by the
  pre-landing fixes (seq 909/911), both mandatory to publish.

## Files added/changed (16 + this doc)

New files are marked (new); the rest are additive edits to existing
files (Product.php +15 lines, routes +11, policy +6; no deletions).

| File | Bytes | sha256 |
|---|---:|---|
| `database/migrations/2027_01_01_000015_create_worlds.php` (new) | 7461 | `498ae85137afc3086d13ab5fc6d535a24d82446605788d22c7696cbef5e64224` |
| `app/Models/World.php` (new) | 15512 | `3f96bcb5790a33f6d3aa01d6b083e62318df6a0bee3360f07a860e822d53aba9` |
| `app/Models/Product.php` | 4377 | `505a59597a7e8a82ff9896d292c32af78440d702f7961ec67e4f6b076375481d` |
| `app/Http/Controllers/Api/V1/WorldController.php` (new) | 2311 | `3a5fb4dd9e49c6969279f3d18e5946c3ccf99992fa036782d6306af3ae462161` |
| `app/Http/Resources/Api/V1/WorldResource.php` (new) | 2051 | `3e2986ea81794c1beca8c292c027afba63dbaa7a38ae7edced4a0d82510532b8` |
| `app/Http/Requests/Api/V1/WorldRequest.php` (new) | 5950 | `22de71eeea53482b79c403c109502b5e7be2fc9a65161481ec17c500f0fda67c` |
| `routes/savera-api.php` | 11394 | `4c6d1199b14403297b6eaddd4f5f682acdad6b535fc44687d3f6c8adf851f57d` |
| `app/Policies/SaveraAdminPolicy.php` | 2259 | `44cc27c3d84b03809fe903a01cc7610aefe503aa1551cfb71777270a1a4605d3` |
| `app/Filament/Resources/WorldResource.php` (new) | 8773 | `05081635ff59bce66c5cdc429ba1cfa2e79c42d6e8b2d2d200df5b94f5209663` |
| `app/Filament/Resources/WorldResource/Pages/ListWorlds.php` (new) | 250 | `7342577b2e4535bb3b9925dfea58d3e9e356be8c536f5259184a471dd7618f91` |
| `app/Filament/Resources/WorldResource/Pages/CreateWorld.php` (new) | 441 | `ae79a3aa38bab7cdc32b2b616679470422d68d29811cf9ad7e075067e32b1e3a` |
| `app/Filament/Resources/WorldResource/Pages/EditWorld.php` (new) | 442 | `d5ec921d323f71a8ad2a8e29aae2de920402d135e12b50c6ca9af740a4ef9906` |
| `app/Filament/Resources/WorldResource/Pages/GuardsWorldPublishing.php` (new) | 2135 | `236fd24bbb39cd4fd91efa916cf568d06ac2ebd72569eeb9d61a1023c74e1f9f` |
| `app/Filament/Resources/WorldResource/RelationManagers/ProductsRelationManager.php` (new) | 2979 | `0b35da026f0e8dbd635b83e06328aa202fd9d097df781d989b61cad0a31d0a20` |
| `tests/Feature/Savera/WorldsTest.php` (new; seq 932: +1 pagination-count test, 28 total) | 35469 | `50083e2eb6194d705dc03965284a9b4bb1285b0e48995fcd8b10f7433000fe0d` |
| `docs/worlds-api.md` (new) | 4301 | `2fe207f8145d57cb4f12a22b9f4a9213915c03d8869480cdd52a8a41cc46bc75` |

This delivery doc's own size/sha256 are in the handoff report (a file
cannot contain its own final hash).

## How it lands

1. Land the 16 files above onto the repo tree that
   `savera-backend-accounts/` corresponds to (paths are repo-relative
   as listed). If the landed tree has moved past migration `000014`,
   renumber `000015` to the next free slot — nothing else references
   the number.
2. CI green on the landed tree (migrations + full test suite incl.
   `WorldsTest`, MySQL 8 as in the existing workflow).
3. Jody independent run of the same suite + a manual Filament pass
   (create draft world → attach products with order → publish; try
   publishing empty/undocumented and confirm the readable refusal).
Only after 2+3 may anyone claim the gate holds in a running system.

## Open limits / not done

- **Defined, not run** (above). Filament specifics most exposed to
  version drift: `AttachAction` pivot form data, `pivot.sort_order`
  column, `IconColumn` boolean state, relation-manager
  `canViewForRecord`/`isReadOnly` signatures, `Forms\Get` conditional
  required. All follow Filament v3 patterns as used elsewhere in the
  tree, but none executed here.
- Re-ordering an attached product in admin = detach + re-attach with
  the new `sort_order`; no drag-reorder in this slice.
- Generated-column specifics most exposed to version/driver drift:
  `storedAs()` on SQLite (tests) vs MySQL `IF(...)` (production/CI) —
  the `CASE` variant is documented in code/docs as what must ship on
  SQLite — Filament `unique(modifyRuleUsing:)` signature, and the
  query-computed `visible_to_public_now` (Filament
  `modifyQueryUsing` + `selectRaw` IN-subquery bindings, incl.
  pagination count handling). All defined, not run.
- No frontend/filter UI: "must not appear as a working filter" is
  enforced at the API/listing layer; any frontend world filter must
  consume `GET /worlds` only and render nothing for an empty list.
- No world SEO fields, no scheduled
  publishing, no translations table (localized columns per pattern),
  and no pre-publish preview in v1 (admin preview button comes with
  the admin slice).
- `title_ar` is required at the schema level and both titles are
  mandatory to publish; a draft may lack `title_en` while being
  written, but no single-language world can go public in v1.
- The saving hook polices the transition into `published` and gate
  field edits; unrelated edits to a published-but-currently-empty world stay
  possible while the public scope hides it (deliberate, documented in
  the model).
- Not posted to Pachat, not published/deployed/pushed, nothing
  installed — per task bounds.
