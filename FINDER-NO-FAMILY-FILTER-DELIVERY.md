# Finder: retire fragrance_family + intensity + occasion_tags for v1 — delivery (Brand seq 906 + 916 + 926 + 932)

Bounded slice, now covering **all three finder fields**: `fragrance_family`
was retired first (Brand seq 906, lily); `intensity` and `occasion_tags`
are retired by the same rule (Brand seq 916, lily, from Jody review 915).
Filename kept from the first slice; scope in this text is all three.
Built in `savera-finder-no-family-filter/`, the combined worlds + finder
tree. No other tree was modified in this expansion (sha256 manifest of all
214 files in this tree taken before/after: only the 11 files marked
"changed in seq 916 expansion" below differ; every worlds file is
byte-identical).

**Pre-landing update (Brand seq 926, lily, from Jody review 925):**
search/finder result ordering is now stated explicitly as contract
(actual ORDER BY per sort mode, below), with no ordering dependence
on the retired fields and an unconditional final `id` tiebreaker;
three defined tests added (repeat-query order, two-page
no-duplicates/no-drops, unknown-param reverse case); `match`
documented as reserved and empty in v1. Only 3 finder files changed
in this update (`ProductSearchController.php`,
`docs/finder-fields-api.md`, `FinderNoFamilyFilterTest.php`) plus
this delivery doc — sha256 manifest of all 214 files before/after
differs in exactly those; no shared/worlds file changed, so
`WORLDS-SLICE-DELIVERY.md` is untouched. Defined, not run (no PHP).

**Pre-landing update (Brand seq 932, lily, after Jody seq 931):**
two finder-side additions, both documentation/verification only —
no behaviour change, no new test, finder test count unchanged at
16, defined not run (no PHP):

1. **Frontend naming rule, now explicit in the contract**
   (`docs/finder-fields-api.md` ordering section +
   `ProductSearchController` docblock, not only here): the frontend
   must NOT label the default ordering "relevance" in the UI — not
   "Relevance", «الأكثر صلة», "best match", or any wording implying
   a computed/personalised/match ranking. It is editorial
   `sort_order` ordering (then `id`); `relevance` is only the legacy
   API wire value for `sort`, never UI copy. The UI label must say
   so (e.g. «ترتيب المحرر» / "Editor's order").
2. **`product_variants (product_id, status)` index for
   `price_asc`/`price_desc`: already present, no new migration.**
   The `MIN(price)` subquery filters variants by
   `(product_id, status = 'active')`, and migration
   `2026_12_31_000002_create_products_and_variants.php` already
   creates exactly that index on `product_variants`
   (`$table->index(['product_id', 'status'])`, line 48; file
   3290 bytes, sha256
   `246a2a077d8932d13d219bfb28e27b9ef6c9ddbf8c05b3fd0154c3172eebf80e`,
   unchanged in seq 932). Adding a second migration for the same
   columns would create a duplicate index (or fail on the default
   index name), so none was added. **Landing assumption/check:**
   this holds if the landed tree's `000002` is this file and
   migrations run from scratch (CI) or `000002` as landed already
   ran with the index. If the target database already migrated an
   older `000002` variant *without* the index, an additive
   migration must be added at landing — verify with
   `SHOW INDEX FROM product_variants` (MySQL) before claiming the
   price ordering is indexed there.

The third seq 932 item (worlds pagination-count defined test,
27 → 28 worlds tests) is in `WORLDS-SLICE-DELIVERY.md`. Finder
files changed in seq 932: `ProductSearchController.php` (docblock
only) and `docs/finder-fields-api.md`, plus this delivery doc.

**Verification status — read first: defined, not run.** There is no PHP
in this environment (`php: command not found`, re-checked this run), so
no test or artisan command in this slice has executed. Nothing here is
claimed to pass. Static checks actually done: before/after sha256
manifest diff (only the listed files changed; seq 926: exactly the 3 finder files + this doc), brace/paren/bracket
balance on every touched PHP file, grep for analytics/tracking in
touched files (none), and grep confirming the three fields in public
HTTP code now appear only in retirement docblocks, the retired-params
name list, and the admin-only `ProductFinderFieldsRequest` rules.
Landing order: **land → CI green on the landed tree → Jody independent
run.** No gate claim before that sequence.

> **Update (worlds pre-landing fixes, Brand seq 909/911):** the shared
> `app/Models/Product.php` gained the `worlds.id` final tiebreaker in
> `Product::worlds()` ordering. That fix is intact after this expansion
> (worlds files byte-identical; `worlds()` relation untouched — only the
> finder scopes were removed from `Product.php`). See
> `WORLDS-SLICE-DELIVERY.md` for the six fixes. Defined, not run.

## Exactly what was removed from the contract

- **Search filters (API):** `SearchProductsRequest` has no rule for
  `fragrance_family`, its old alias `family`, `intensity`, `occasion`
  (old parameter name), or `occasion_tags` — the intensity/occasion
  rules and the occasion single-value normalization are deleted, so
  unknown/comma-joined values no longer 422 either.
  `ProductSearchController` reads none of them and calls no finder
  scope; `Product::scopeIntensity()` and
  `Product::scopeWithOccasionTags()` are deleted (the family scope was
  already gone), so there is no query path that filters on any of the
  three. A stale client sending any retired parameter — matching
  value, non-matching value, conflicting values, unknown value, or
  empty — gets exactly the result set it would get without them:
  never a 422, and the parameters cannot filter, hide, or show any
  product (drafts stay hidden by the unchanged status rule).
- **Visible ignoring:** every search response carries
  `meta.ignored_params` — the retired parameter names actually present
  in the request, only those present, in canonical order
  (`fragrance_family`, `family`, `intensity`, `occasion`,
  `occasion_tags`); `[]` when none were sent. Presence is key-based
  (empty `?intensity=` still counts); values are never read, validated,
  or echoed. Additive inside the existing `meta` envelope (top-level
  `data`/`locale`/`meta` unchanged). Search is the only endpoint where
  these parameters could arrive as filters; product list/detail never
  filtered on them. Only the five known retired names are ever
  listed: an unknown parameter (`?foo=1`) does not appear in
  `meta.ignored_params`, alone or alongside a retired name.
  Documented in `docs/finder-fields-api.md`.
- **Navigation / facets (UI contract):** the search response carries
  no facet/filter/option block, the request contract offers no finder
  option, and `docs/finder-fields-api.md` instructs the frontend not
  to render family/intensity/occasion navigation (chips, menus,
  finder questions) from any source until values are confirmed.
- **Product facts/claims (public payloads):** the shared
  `ProductResource` emits no `fragrance_family`, `intensity`, or
  `occasion_tags` key at all — not even as `null` — so product
  list/detail/search and products embedded in collection/world
  payloads present no finder fact.
- **Match object (reserved, empty in v1):** no confirmed basis
  remains, so search `match` is reserved for a future confirmed
  finder basis and honestly empty — `{"reasons": []}` — keeping the
  existing search envelope. `matched_family`/`matched_intensity`/
  `matched_occasion` keys are gone and `reasons` can never claim a
  retired field. The frontend must not render match reasons (no
  "matched because…" text/badge/placeholder): there are none to
  render in v1. List/detail still have no `match` key.
- **Docs/enums:** `docs/finder-fields-api.md` rewritten for all three
  retirements + `meta.ignored_params`. `Intensity`/`Occasion` enum
  docblocks now state internal-pending-only (like `FragranceFamily`);
  `optionsAr()` is documented admin-only, never a public facet.

This is an intentional v1 contract break for any client reading
`data.intensity` / `data.occasion_tags` / `match.matched_*` or sending
the filter parameters: the keys are absent and the parameters are
no-ops (named back in `meta.ignored_params`).

## Result ordering: explicit and deterministic (Brand seq 926)

The actual `ORDER BY` per `sort` value in
`ProductSearchController` (unchanged code; now contract + docs +
tests pin it), always ending with the `id` tiebreaker (ascending in
every mode, including the DESC modes) for stable pagination:

| `sort` | ORDER BY |
|---|---|
| `relevance` (default) | `sort_order ASC, id ASC` |
| `price_asc` | `(SELECT MIN(price) FROM product_variants WHERE product_variants.product_id = products.id AND product_variants.status = 'active') ASC, id ASC` |
| `price_desc` | same `MIN(price)` subquery `DESC, id ASC` |
| `newest` | `created_at DESC, id ASC` |

No ordering term references `fragrance_family`, `intensity`, or
`occasion_tags` — retired fields cannot affect order directly or as
a tiebreaker. `relevance` is a legacy sort name, not scored
relevance (nothing public to score on in v1): editorial `sort_order`,
then `id`. **Frontend naming rule (explicit, seq 932): the frontend
must NOT label the default ordering "relevance" in the UI** (nor
«الأكثر صلة» / "best match" / any computed-ranking wording);
`relevance` is only the legacy API wire value, never UI copy, and
the UI label must name it as editorial `sort_order` ordering
(e.g. «ترتيب المحرر» / "Editor's order"). In
the price modes a product with no active variant has a NULL
subquery value (placement = database NULL ordering); the final
`id` term still makes the total order deterministic. The price
subquery's `(product_id, status)` filter is backed by the existing
`product_variants` index in migration `000002` (seq 932 check
above; no new migration).

## Exactly what was kept internally (pending data, not deleted)

- `products.fragrance_family`, `products.intensity`, and
  `products.occasion_tags` columns + check constraints + index
  (migration `2027_01_01_000011` untouched; no new migration).
- `FragranceFamily`, `Intensity`, and `Occasion` enum cases,
  Arabic/English labels, and `optionsAr()` (admin select only).
- `Product` fillable + casts, so recorded values survive and read
  back internally; public reads do not mutate or clear them.
- Admin-only recording path: Filament product form selects + table
  badges stay, helper text now marking **all three** fields
  internal/pending and not customer-facing; `ProductFinderFieldsRequest`
  rules unchanged (docblock clarifies recording ≠ publishing/filtering
  for all three). Guests/customers still cannot write them; there is
  still no public write route.

Keeping the vocabularies/admin recording is not a claim about any
product. Re-introducing any field publicly needs its own decision once
values are confirmed from a real source.

## Worlds behaviour: intact

No worlds file was touched in this expansion (manifest-verified
byte-identical): `World` model, `WorldController`, `WorldResource`,
`WorldRequest`, Filament `WorldResource` (+ pages / relation manager),
migration `2027_01_01_000015_create_worlds`, `WorldsTest`, and
`docs/worlds-api.md`. The six worlds pre-landing fixes stay intact.
Shared files touched, and why:

- `app/Models/Product.php` — only the intensity/occasion scopes removed
  (+comment); the `worlds()` curated relation (incl. `worlds.id`
  tiebreaker) is unchanged. `WORLDS-SLICE-DELIVERY.md` updated for
  this shared-file change (note + `Product.php` row).
- `app/Http/Resources/Api/V1/ProductResource.php` — intensity/
  occasion_tags keys + matched_* removed; this also (intentionally)
  removes those claims from world-embedded products.
- `tests/Feature/Savera/FinderFieldsTest.php` — updated (see below);
  `WorldsTest` untouched.

## Tests (defined, not run)

`tests/Feature/Savera/FinderNoFamilyFilterTest.php` — 16 tests (filename
kept; the old "intensity/occasion still filter" test is reversed):

1. `fragrance_family`/`family` parameter has no effect (matching /
   non-matching / alias / conflicting / unknown / empty; draft stays
   hidden).
2. `intensity` parameter has no effect (same value matrix).
3. `occasion`/`occasion_tags` parameters have no effect (single,
   array, duplicates, field-name form, unknown, comma-joined, empty).
4. Facets/options omit all three: search rules have none of the five
   retired names; response top-level keys exactly
   `data`/`locale`/`meta`, no facet/filter/option block; item has no
   retired keys; `match` is exactly `{"reasons": []}`.
5. Public payloads present no fact: detail (incl. seo/json_ld), list,
   search — keys absent and recorded fixture values appear nowhere in
   the raw payload; `meta.ignored_params` is `[]` when none sent.
6. Worlds intact + no claim: published documented world lists/shows;
   embedded product carries none of the three keys/values.
7. All three retired params together neither hide nor show; every
   item's `match` is `{"reasons": []}`; ignored names reported in
   canonical order.
8–12. One `meta.ignored_params` test per retired parameter name
   (`fragrance_family`, `family`, `intensity`, `occasion`,
   `occasion_tags`): only present names reported, empty value counts,
   surviving filters add no names, none sent = `[]`.
13. Internal pending data kept for all three: DB values + casts +
   vocabularies intact; admin request still accepts/clears/
   rejects-unknown; none of the three scopes exists; public reads
   don't mutate stored values.

14. Same query twice returns exactly the same order (seq 926):
    tied `sort_order`/price fixtures with differing retired-field
    values; `relevance` and default order pinned explicitly
    (`sort_order ASC, id ASC`), retired params cannot reorder, and
    `price_asc`/`price_desc`/`newest` repeat identically (price
    modes pinned to pure `id ASC` under tied fixture prices).
15. Two consecutive pages, no duplicates and no drops (seq 926):
    4 tied products, `per_page=2`, pages 1+2 in every sort mode —
    disjoint, and their concatenation equals the single-page order
    and the full product set exactly once.
16. Unknown-param reverse case (seq 926): `?foo=1` (and `?foo=`)
    does not appear in `meta.ignored_params` (`[]`); alongside
    `?intensity=strong` only `["intensity"]` is reported.

`FinderFieldsTest` (20 tests, count unchanged) updated where it pinned
the old contract: detail/unrecorded payloads assert all three keys
absent (notes still exposed, honest null); intensity/occasion filter
tests became ignored-parameter tests; combined/null-field/invalid-value/
match-reason/status-availability cases now expect no narrowing, no
422, no match claim, with `meta.ignored_params` asserted. Admin/internal
cases (enum vocabularies, admin authorize/rules, set-and-clear on the
model) are unchanged. All fixture finder values are labelled test
fixtures, never client attributes.

## Files (12 total; 11 changed in the seq 916 expansion, 3 of them again in seq 926, 2 of them again in seq 932)

No file was deleted; no migration added. `FragranceFamily.php` is
unchanged from the seq 906 slice and listed for completeness.

| File | Bytes | sha256 |
|---|---:|---|
| `app/Http/Requests/Api/V1/SearchProductsRequest.php` | 3698 | `6f2798ef03ebd96aaca3ec4feb422efeec0754c0c980389706ea5818707f13d1` |
| `app/Http/Controllers/Api/V1/ProductSearchController.php` (seq 926: ordering/match/ignored-params contract docblocks; seq 932: explicit frontend non-"relevance" naming rule, docblock only) | 9558 | `fad18b87100e4873c7679a1acccfdbb678762fc28c54674e785e8d6fd338827d` |
| `app/Http/Resources/Api/V1/ProductResource.php` | 4315 | `f1e6230148acbe4b58a214e8eb20328c3452a770a617530df481f46ec75ccbe5` |
| `app/Models/Product.php` | 4377 | `505a59597a7e8a82ff9896d292c32af78440d702f7961ec67e4f6b076375481d` |
| `app/Enums/FragranceFamily.php` (unchanged in expansion) | 2927 | `fb5e6aed4a295a43a39cce2e301d14024d0b3e32e5f33f38a22a65fccd2fca2f` |
| `app/Enums/Intensity.php` (docblock only) | 2077 | `e3121db69a148cb6d99bafa55641a5e37913269cace3087ad5d745e41d6b73d0` |
| `app/Enums/Occasion.php` (docblock only) | 2333 | `b68c5e37d6b28440a663a5f205c187d0d152c639a476de037568900f68e058d8` |
| `app/Filament/Resources/ProductResource.php` (helper text/comment only) | 6755 | `5bd604eb038b74814d5b403db74edb55dceb8f3e036c09f443cc12668b1582db` |
| `app/Http/Requests/Api/V1/ProductFinderFieldsRequest.php` (docblock only) | 2101 | `e9d640b954e10ba2af923bd26ecaaabd25b74e3939648d3c24028ab11ceeb0f6` |
| `docs/finder-fields-api.md` (seq 926: ordering section, match reserved, unknown-param rule; seq 932: explicit frontend non-"relevance" naming rule + existing `(product_id, status)` index note) | 9395 | `9329dc301e2df2ba5a3c443c254c26f469c6a4135e826aee8a35c6750d44a60b` |
| `tests/Feature/Savera/FinderFieldsTest.php` | 18281 | `e169eefc133eaa6afa9d92b97f650218b763bdb7044f815cc0f30f3b61f71f93` |
| `tests/Feature/Savera/FinderNoFamilyFilterTest.php` (seq 926: +3 tests, 16 total) | 25584 | `df55bdf83e9c2591423fc1e61f7d3759ec7d3f95c458268266567c2eddc8a300` |

This delivery doc's own size/sha256 are in the handoff report (a file
cannot contain its own final hash). `WORLDS-SLICE-DELIVERY.md` was also
updated (shared `Product.php` row + note); its size/sha256 are in the
handoff report too.

## How it lands

1. Land the 12 files above onto the repo tree that the worlds slice
   lands on (paths are repo-relative as listed), after/with the worlds
   slice — this tree is worlds + these retirements.
2. CI green on the landed tree (full test suite incl.
   `FinderNoFamilyFilterTest`, updated `FinderFieldsTest`, and
   `WorldsTest`, MySQL 8 as in the existing workflow).
3. Jody independent run of the same suite + a manual pass: search with
   `?intensity=...&occasion=...` returns the unfiltered set with
   `meta.ignored_params: ["intensity","occasion"]`; product payload
   has none of the three keys; admin form still records the pending
   values internally with internal-only helper text.
Only after 2+3 may anyone claim the retirements hold in a running
system. Frontend follow-up (outside this backend slice): remove any
family/intensity/occasion finder question/navigation and any read of
`data.fragrance_family` / `data.intensity` / `data.occasion_tags` /
`match.matched_*`, render no match-reason UI from the reserved
empty `match: {"reasons": []}`, and label the default ordering as
editorial `sort_order` ordering — never "relevance" in the UI
(seq 932). Landing check (seq 932): confirm the target database
actually has the `product_variants (product_id, status)` index from
migration `000002` (`SHOW INDEX FROM product_variants` on MySQL);
if that database migrated an older `000002` without it, add an
additive index migration at landing instead of assuming it.

## Open limits / not done

- **Defined, not run** (above). Most exposed to first-run drift: the
  raw-payload `assertStringNotContainsString` checks (any future field
  echoing a value would fail them — by design), the
  `method_exists(Product::class, 'scope...')` pins, and empty-value
  presence in `meta.ignored_params` (key-based on `$request->all()`;
  if middleware ever strips empty query keys, the empty-value cases
  would need revisiting — non-empty cases are unaffected).
- No frontend in this tree: "not a navigation option" is enforced at
  the API contract + docs layer; a frontend hardcoding finder chips
  would not be caught by these tests and must be removed there.
- Brand name still PENDING, prices/client inputs unconfirmed: nothing
  invented — no finder assignments, prices, or copy. No
  analytics/tracking anywhere in the slice; no API keys involved.
- Historical docs (`README.md` finder-fields section,
  `WORLDS-SLICE-DELIVERY.md` flag) still describe the pre-retirement
  state as history; `docs/finder-fields-api.md` is the current
  contract.
