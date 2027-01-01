# Finder fields API (Scent Worlds + Finder v1, section 6)

Backend slice on top of PHASE 05. Brand name is still PENDING; nothing
here hardcodes it. Concentration (EDP/EDT/Parfum) is **not** included —
the source document leaves it to a client decision that is still open.

## All three finder fields: retired from public filtering for v1

`fragrance_family` was retired first (Brand seq 906). `intensity` and
`occasion_tags` are now retired by the same rule (Brand seq 916, lily,
from Jody review 915). All three are client-pending and unconfirmed,
so none of them is part of the v1 public contract, in any form:

- **Not filters:** `GET /api/v1/search` has no `fragrance_family`,
  `family` (old alias), `intensity`, `occasion` (old parameter name
  for `occasion_tags`), or `occasion_tags` parameter. A stale client
  sending any of them — with a matching value, a non-matching value,
  conflicting values, an unknown value, or an empty value — gets
  exactly the result set it would get without them: never a 422, and
  the parameters must not filter, hide, or show any product. Status
  and availability rules are unchanged (active products only, same
  stock gate; a draft carrying a requested value stays hidden).
- **Not navigation/facet options:** the search response carries no
  facet / filter / option block, and the frontend must not render
  family, intensity, or occasion navigation (chips, menus, finder
  questions) from any other source either, until values are confirmed
  from a real source.
- **Not product facts/claims:** no public payload carries a
  `fragrance_family`, `intensity`, or `occasion_tags` key — not even
  as `null`. This holds for product list/detail/search and for
  products embedded in collection/world payloads (shared
  `ProductResource`).

### Visible ignoring: `meta.ignored_params`

Ignoring is not silent. Every search response carries
`meta.ignored_params`: the names of retired parameters actually
present in the request, in canonical order
(`fragrance_family`, `family`, `intensity`, `occasion`,
`occasion_tags`), listing **only** those present. Presence is
key-based — `?intensity=` (empty) still counts as sent. Values are
never read, validated, or echoed. When no retired parameter was
sent, the list is empty:

```json
"meta": {
  "current_page": 1,
  "last_page": 1,
  "per_page": 12,
  "total": 2,
  "ignored_params": ["intensity", "occasion"]
}
```

This applies to the search endpoint, the only endpoint where these
parameters could arrive as filters; product list/detail take no
filter parameters and never filtered on them. `ignored_params` is
additive inside the existing `meta` envelope — `data` / `locale` /
`meta` top-level keys are unchanged.

Only the five known retired names above are ever listed. An unknown
parameter (e.g. `?foo=1`) does **not** appear in
`meta.ignored_params` — it is simply not a search parameter — and
sending one alongside a retired parameter reports only the retired
name (`?foo=1&intensity=strong` → `["intensity"]`).

What stays is internal pending data only: the
`products.fragrance_family`, `products.intensity`, and
`products.occasion_tags` columns, the `FragranceFamily`, `Intensity`,
and `Occasion` enum vocabularies, the model casts, and the admin-only
recording path (Filament form / `ProductFinderFieldsRequest`), so
values can be recorded and reviewed internally without being
published as facts. Nothing is deleted. Worlds are curated manually
and are never derived from these fields. Re-introducing any of them
publicly is a new product decision once values are confirmed from a
real source — not a wiring fix.

## Fields on every public product payload

`GET /api/v1/products`, `GET /api/v1/products/{slug}` and
`GET /api/v1/search` results carry, via the shared `ProductResource`,
the usual product fields (slug, localized name/description, variants,
collections when loaded) plus:

| Field | Type | Meaning |
|---|---|---|
| `notes` | string \| null | From `product_translations` (PHASE 05), locale-aware. |

There are no `fragrance_family` / `intensity` / `occasion_tags` keys
(see the retirement above) — not even null placeholders, so the
frontend renders no «قيد التسجيل» slot for them in v1. **Null means
"not recorded yet"** for `notes`; the API never invents a value, and
no value is derived from the product name or the notes text.

**Notes fallback:** `translation[requested locale]` →
`translation[other locale]` → `null` (`Product::localized()`; there is
no legacy notes column). So an Arabic-only notes text is served to an
English request until English notes are recorded, rather than blanking
the field. Empty-string notes count as missing.

## Search filters

`GET /api/v1/search` accepts the PHASE 05 filters only: `q`,
`collection`, `availability`, `min_price` / `max_price`, `sort`,
`per_page` / `page`. There are no finder filters in v1 (see above);
sending a retired parameter changes nothing and is reported in
`meta.ignored_params`. An unknown collection slug still returns an
honest empty `data: []`; invalid values for the surviving parameters
keep their existing validation behaviour. This slice does not
implement the Finder's weighted scoring (document section 3); with no
confirmed finder fields, there is nothing public to score on in v1.

## Result ordering (explicit and deterministic)

Search result order is part of the contract, not an implementation
detail. The actual `ORDER BY` for each `sort` value is:

| `sort` | ORDER BY |
|---|---|
| `relevance` (default) | `sort_order ASC, id ASC` |
| `price_asc` | `(SELECT MIN(price) FROM product_variants WHERE product_variants.product_id = products.id AND product_variants.status = 'active') ASC, id ASC` |
| `price_desc` | same `MIN(price)` subquery `DESC, id ASC` |
| `newest` | `created_at DESC, id ASC` |

Every ordering ends with the `id` tiebreaker — ascending in all
modes, including the `DESC` ones — so the total order is
deterministic and pagination is stable: when the primary key ties
(same `sort_order`, same minimum price, same `created_at`), products
are ordered by `id`, and consecutive pages neither duplicate nor
drop a product. Repeating the same query returns exactly the same
order.

No ordering term references `fragrance_family`, `intensity`, or
`occasion_tags`: retired fields cannot affect result order,
directly or as a tiebreaker, whatever values are recorded
internally or sent as (ignored) parameters.

Two honest caveats. `relevance` is a legacy sort name, not scored
relevance — with no confirmed finder fields there is nothing public
to score on in v1, so it means the editorial `sort_order`, then `id`.

**Frontend naming rule (explicit, Brand seq 932): the frontend
must NOT label the default ordering "relevance" in the UI** — not
"Relevance", not «الأكثر صلة», not "best match" / «الأقرب ليك», and
not any other wording that implies a computed, personalised, or
match-based ranking. Nothing is scored, so that label would claim a
ranking that does not exist. `relevance` is only the legacy API
wire value for `sort`; it is never UI copy. The frontend label for
the default ordering must say what it is: editorial ordering by
`sort_order` (e.g. «ترتيب المحرر» / "Editor's order", or
«الترتيب الافتراضي» / "Default order" — final copy is the
frontend's, the honesty constraint is not optional).

And in the price modes a product with no active variant has a
`NULL` subquery value whose placement follows the database's NULL
ordering; the final `id` term still makes the order deterministic.
The `price_asc` / `price_desc` `MIN(price)` subquery filters
`product_variants` by `(product_id, status = 'active')`; that pair
is indexed by the existing migration
`2026_12_31_000002_create_products_and_variants`
(`$table->index(['product_id', 'status'])` on `product_variants`),
so the price ordering does not need a new index (verified in the
seq 932 pass; see the finder delivery doc for the landing check).

## Match object (search results only): reserved and empty in v1

Every search result still carries a `match` object (existing search
envelope), but it is **reserved** for a future confirmed finder
basis and is empty in v1:

```json
"match": {
  "reasons": []
}
```

There are no `matched_family` / `matched_intensity` /
`matched_occasion` keys, and `reasons` never claims a retired field —
it is always `[]` in v1, whatever retired parameters were sent.
The frontend must not render match reasons from it, because there
are none: no "matched because…" text, badge, or placeholder
implying a match was computed. An empty `reasons` list means no
match UI at all in v1. Product list and detail responses have no
`match` key at all.

## Who can write the fields

The owner/admin, internally only, in the Filament product form
(Arabic labels «عائلة العطر» / «قوة العطر» / «يناسب إمتى؟», all
optional, helper text marks each internal/pending and not
customer-facing). `ProductFinderFieldsRequest` carries the same
vocabularies as validation rules for the PHASE 08 admin; its
`authorize()` is admin-only, so guests and customers can never write
finder fields. There is no public write route in this slice.
Recording a value there publishes nothing: no customer payload,
filter, facet, or navigation reads any of the three fields in v1.
