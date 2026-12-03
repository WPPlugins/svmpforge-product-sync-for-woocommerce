# Sync Modes and Field Rules: the Synchronization Rules Guide

- **Version:** 0.1-draft
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval together with canonical spec v1.2 (open decision D-29: default `local_edit_policy`).
- **Binding source:** [`canonical-spec.md`](canonical-spec.md) v1.2, mainly §15 (relationships and modes), §16 (per-destination rules), §5.3 (deltas, stock), §8 (conflicts) and §17.3 (catch-up). Where this guide and the spec disagree, the spec wins.
- **Audience:** store administrators who configure sync (sections 1–7, 9), and developers who implement or test it (sections 4–8, 10).
- **Related:** [`synchronization-engine.md`](synchronization-engine.md) (flows and sequence diagrams), [`../compatibility/woocommerce-product-mapping.md`](../compatibility/woocommerce-product-mapping.md) (field-by-field WooCommerce mapping), [`../operations/installation-and-configuration.md`](../operations/installation-and-configuration.md) (where to click).

Labels: **[V]** verified against an official source, **[K]** working knowledge to re-verify in Phase 3, **[P]** our design decision pending approval. Everything in this guide is [P] unless marked otherwise, because the behaviour is our design.

---

## 1. The model in one page

| Concept | What it is | Where it lives |
|---|---|---|
| **Source** | The one store whose product is the record for a product (GPID). Only the source emits versions. | `svmp_map` role `source`; product meta `_svmp_role = source` |
| **Copy** | The same product on another store. | `_svmp_role = copy` |
| **Relationship** | A directed pair `source → destination` with a **mode**, a **local edit policy**, a **conflict policy** and **rules**. | `svmp_relationships` (`rel_…`) on the Hub |
| **Mode** | `one_way` (default) or `two_way`. Says whether the destination may send changes back for this source's products. | relationship `mode` |
| **`incoming_fields`** | Two-way only: the exact fields the destination may send back. Empty by default. | relationship |
| **`local_edit_policy`** | What happens when someone edits a synced field on the destination. | relationship |
| **Field rule** | Per field and per destination: *synced*, *excluded*, or (proposed) *set on create only*; plus mapping, price rules and similar. | rule set (`svmp_rules`) + relationship override JSON |
| **Routing** | The set of **active** relationships. No relationship, no traffic. | Hub Router |

Three guarantees hold whatever you configure:

1. **One writer per product.** Every product field change that reaches copies is a new version emitted by the source. Two-way changes travel *through* the source; they are never applied copy-to-copy.
2. **Excluded means untouched.** An excluded field is omitted from the payload. The destination never writes, clears or resets it. Absent never means empty (spec §16).
3. **No silent overwrite on configuration change.** Any change that would overwrite existing destination data shows a confirmation with counts first, and re-including a field never back-fills by itself (spec §15, §16).

Stock under the shared-stock model is the one exception to "only the source writes": every store's sales travel as signed deltas to every other linked store, in every mode (spec §5.3 rule 3, §15). It is configured with the inventory model (section 6), not with the mode.

---

## 2. Relationships

### 2.1 Fields of a relationship (spec §15)

| Field | Values | Default | Notes |
|---|---|---|---|
| `id` | `rel_` + ULID | — | |
| `source_site`, `destination_site` | `site_…` | — | One relationship per ordered pair. |
| `mode` | `one_way`, `two_way` | `one_way` | |
| `status` | `active`, `paused`, `draft` | `draft` on creation | Only `active` relationships route. `paused` queues deliveries as `paused` (nothing is lost). `draft` is for preparing rules before the first sync. |
| `incoming_fields` | list of field keys | `[]` | Ignored when `mode = one_way`. |
| `local_edit_policy` | `protect_excluded_only`, `allow_and_keep`, `allow_until_next_change` | `protect_excluded_only` (D-29) | Section 3.3. |
| `conflict_policy` | `source_wins`, `master_wins`, `latest_wins`, `manual` | `source_wins` | Only used for `incoming_fields` and `stock.set` (spec §8). |
| `rule_set_id` + override JSON | | network rule set | Section 4. |
| `created_by`, `updated_at` | | | Every change is audited (spec §9.6). |

### 2.2 Direction is per product, not per store

A relationship `A → B` says: *products whose source is A* go to B. It says nothing about B's own products.

- Products **created on B** become B's own primary products (B is their source). They travel only along relationships whose source is B (spec §15, "Product creation direction").
- A one-way relationship `A → B` does **not** send B's products to A. If you want that, add a second relationship `B → A`.
- `A → B` plus `B → A` (both one-way) is **not** two-way sync. It means "A's products go to B, and B's products go to A". Each product still has one writer.
- `two_way` is about the **same** product: it lets B send back changes to selected fields of A's products.

### 2.3 Example network: A → B, C, D

Store A is the main catalogue. Three other stores receive it:

| Relationship | Mode | `incoming_fields` | `local_edit_policy` | Purpose |
|---|---|---|---|---|
| `A → B` | `one_way` | — | `protect_excluded_only` | Franchise store; must look exactly like A, except its own prices |
| `A → C` | `two_way` | `regular_price`, `sale_price`, `date_on_sale_from_gmt`, `date_on_sale_to_gmt` | `protect_excluded_only` | Outlet whose manager is allowed to change prices for the whole network |
| `A → D` | `one_way` | — | `allow_and_keep` | Marketplace store that rewrites some descriptions locally |
| `D → A` | `one_way` | — | `protect_excluded_only` | D also sells a few products of its own, which A lists |

Field rules: B excludes `regular_price` and `sale_price` (section 4). Inventory model: shared stock for all four.

### 2.4 Who can send what to whom (example 2.3)

**Product field changes**

| Change made on | Product's source | Field | Path | Result |
|---|---|---|---|---|
| A | A | `name` | A → Hub → B, C, D | A emits v+1. Each destination receives the field if its rules include it. |
| A | A | `regular_price` | A → Hub → C, D | B does not receive it (excluded); B's price is never touched. |
| B | A | `name` | none (B has no right) | One-way: not sent. If a stale-cache event reaches the Hub it is rejected with **SVMP-E2010**. The copy on B is marked **Drift** and handled by B's `local_edit_policy` (section 3). |
| C | A | `regular_price` | C → Hub (proposed change) → A → Hub → B?, C, D | Two-way, field in `incoming_fields`: the Hub runs conflict detection, forwards to A as a `resolve` apply; A saves and emits v+1, which fans out to every copy per its rules. B still excludes prices, so B is not touched. C's apply of v+1 is a no-op (same hash). |
| C | A | `description` | none | Not in `incoming_fields`: treated like a one-way edit (E2010 at the Hub if it arrives, Drift on C). |
| D | A | `description` | none | One-way. With `allow_and_keep` D keeps its text ("Modified copy"); A's later description changes are skipped for that product on D. |
| D | D | any | D → Hub → A | D is the source of its own products (`D → A`). |
| A | D | `name` (on A's copy of D's product) | none | A is a *destination* in `D → A`, which is one-way: same as row 3. |
| Any | — | create a new product on B | none | B's new product is B's own; there is no relationship with source B, so it goes nowhere. |

**Stock (shared model)**

| Change made on | What travels | Goes to |
|---|---|---|
| Sale, refund restock, cancel, POS on **any** store | `stock.adjusted` signed delta | Every other store that has a linked copy of that stock target, in every mode |
| Admin types a quantity on the source | `stock.set` | Every other linked store |
| Admin types a quantity on a copy | `stock.set` | Every other linked store; subject to the relationship's `conflict_policy` (spec §8) |

Under the **source-authoritative** model only `stock.set` from the source travels; copies' own sales do not propagate (see section 6). Under **independent**, no stock travels.

### 2.5 Choosing a mode

| You want… | Use |
|---|---|
| Copies always identical to the source for synced fields | `one_way` + `protect_excluded_only` |
| Copies identical, but some stores own some fields entirely | `one_way` + exclude those fields for those destinations |
| Copies that may diverge locally after an edit | `one_way` + `allow_and_keep` (or `allow_until_next_change`) |
| A store whose staff may change selected fields **for the whole network** | `two_way` with only those fields in `incoming_fields` |
| Two stores that each own different products | Two one-way relationships, `A → B` and `B → A` |

Do not make every field two-way "just in case". Each incoming field adds a conflict surface (spec §8) and a review workload.

---

## 3. Local edits on destinations

### 3.1 What counts as a local edit

Any change on a copy, made by an admin, Quick Edit, REST (`wc/v3`), import, another plugin or WP-CLI, that goes through WooCommerce CRUD and touches a **synced** field. Writes made by the plugin itself inside `ApplyContext` are never local edits (spec §5.3 rule 4a). Writes that bypass CRUD are not detected at all; reconciliation finds them as drift (spec §5.4).

Edits to **excluded** fields are simply the destination's own data: they are never reported, never sent and never overwritten.

### 3.2 How local edits are recorded

1. The copy's Node adds the field to `_svmp_modified_fields` (spec §4). It does **not** emit a product event for a field the copy does not control (spec §5.3 rule 4b). In one-way mode a copy controls no synced field; in two-way mode it controls exactly `incoming_fields`.
2. The Node reports drift (field names, never values) to the Hub with its digest (`modified_fields`, `drift_fields`; api-specification §5.4) and in each apply result, so the Hub can show **Drift** on the copy.
3. **Backstop:** if a copy-originated product event still reaches the Hub for a field that the relationship does not allow (stale rule cache, mode changed between edit and push, older plugin), the Hub rejects that event with **SVMP-E2010**. E2010 is permanent but **not dead-lettered**: the event is dropped and logged, nothing is retried, and the copy is marked **Drift** (spec §21).

> Spec note: canonical §15 still names SVMP-E2006 for the one-way rejection, while §21 defines E2010 for exactly this case. This guide uses E2010; §15 should be corrected.

### 3.3 `local_edit_policy` options and consequences

| Policy | Edit screen on the destination | A local edit that happens anyway (REST, import, plugin) | Next time the source changes that field | Status shown | Pushed back? |
|---|---|---|---|---|---|
| `protect_excluded_only` (**default**, D-29) | Synced fields are **read-only** with a note "Controlled by &lt;source&gt;" (classic editor; best effort, spec §14). Only excluded fields are editable. | Kept until the next source change of that field. Reported as **Drift**. | Overwritten by the source value. Field removed from `_svmp_modified_fields`. Drift clears. | Drift, then In sync | Never |
| `allow_and_keep` | Synced fields editable, with a warning that the edit makes the field local for this product. | Field becomes **destination-owned for this product**. | **Skipped** for this product on this destination, for as long as the field stays in `_svmp_modified_fields`. | Modified copy | Never |
| `allow_until_next_change` | Synced fields editable, with a warning that the value lasts until the source changes it. | Kept. | Overwritten by the source value; the field leaves `_svmp_modified_fields`. | Modified copy, then In sync | Never |

Consequences to understand before choosing:

- **`protect_excluded_only`** gives the most predictable catalogue. Its cost: staff on the destination cannot fix a typo locally; they must ask the source (or the field must be excluded, or two-way).
- **`allow_and_keep`** can leave products permanently different from the source without anyone noticing. Use the "Modified copies" filter on the Products list and the product comparison view. **Reset to source** on a copy removes the field from `_svmp_modified_fields` and queues a reconcile delivery for that product with the current source values [P].
- **`allow_until_next_change`** makes the outcome depend on timing. A local fix survives a day, or a minute.
- Two-way `incoming_fields` are not local edits: they are proposals to the source. The policy applies to all **other** synced fields of a two-way relationship.
- Per-field overrides of the policy (for example `allow_and_keep` only for `menu_order`) are carried in the relationship override JSON [P]. The spec defines the policy per relationship; per-field overrides need owner confirmation with D-29.

### 3.4 Two-way changes in detail

1. A user on C changes `regular_price` of A's product. `regular_price` is in `incoming_fields` of `A → C`.
2. C emits `product.updated` with only that field, `emitting_site = C`, `base_version` = C's applied version (spec §5.2).
3. The Hub checks the relationship (else E2010), then runs conflict detection (spec §8; window 30 s). The change becomes a **proposed change**.
4. The Hub sends it to A as a `resolve`-type apply. A saves it inside `ApplyContext` and emits v+1 explicitly (with `emitting_site = A`).
5. v+1 is distributed to every copy whose rules include the field, **including C**. On C it is a no-op because the field hash already matches (spec §5.3 rule 1).

Why there is no loop: C's apply of v+1 runs in `ApplyContext`, so C emits nothing; A's re-emission has A as emitting site and is a normal source change, never a new proposal (spec §15).

If A is offline, the proposal waits in A's lane (`held`) and C keeps its local value; other copies receive the new price only after A has applied it. C shows "Proposed change pending at source" [P].

### 3.5 Implementation notes [P]

Decisions made while building modes and local edits (Phase 8):

- **What the copy compares with.** After every apply the copy stores the hashes of its *own* field values (`_svmp_local_hashes`). A later save is diffed against these, not against the applied payload, because references (terms, images, linked products) carry local IDs on the copy. Only fields the source has sent (`_svmp_field_hashes`) and the current rules do not exclude count as synced. The Hub sends the copy its policy, its `incoming_fields` and the fields its rules exclude with every delivery (`directives`). A field the rules exclude leaves `_svmp_modified_fields`, even when it was edited before the copy knew.
- **Recorded, not sent.** A local edit of a synced field adds `field → time of the edit` to `_svmp_modified_fields`. The outbox row is dropped, so nothing leaves the store. Each apply result and digest reports the remaining fields. The Hub sets `svmp_map.copy_state` to `drift` under `protect_excluded_only`, or to `modified` under the two `allow_*` policies.
- **`allow_and_keep`** skips kept fields on apply and does not record the source's hash for them. A later reset therefore writes them.
- **Reset to source:** `wp svmp copies reset <gpid> --site=` or `POST admin/copies/{gid}/{site_id}/reset`. It queues one delivery with reason `reset`, carrying every synced field at the current version and the directive `reset_local_edits`. The copy forgets its local edits and writes every field that differs. Create-only fields are not re-sent.
- **Proposals.** On a two-way copy, a save of an `incoming_fields` field becomes `product.updated` / `variation.updated` with `version` = `base_version` = the copy's applied version, and only those fields. The Hub stores it as an event with `origin = proposal`, without changing canonical state, and creates one delivery to the source with reason `proposal`. Fields in the same event that are not allowed are dropped and reported in `dropped_fields`, and the copy is marked Drift. If nothing is allowed, the result is `rejected{E2010}`. The source applies the fields in `resolve` mode and then records a normal change outside `ApplyContext`, so the next version carries `emitting_site` = source and fans out as usual.
- **No loop:** the copy skips an incoming field whose value already equals its own current value (no write, no save hooks). The version coming back from its own proposal is a no-op.
- **Incoming fields are limited** to scalar fields that mean the same on every store. Identity and structure, references with local IDs (terms, images, linked products, attributes), `downloads`, `manage_stock` and `stock_status` are refused (api-specification §7.7).
- **Price rules and incoming prices:** a proposal carries the copy's own value, which under a price rule (for example ×1.10) is not the source's price. The Hub therefore drops `regular_price` and `sale_price` from proposals when a price rule applies to that relationship (E2010 when nothing else is left, and the copy shows Drift).
- **Conflicts** (spec §8) are checked twice. First, when a proposal arrives for a field the source changed after the copy's `base_version`, within the window (`svmp_conflict_window`, default 30 s). An older source change outside the window is not a conflict: the copy changed it later, on purpose. Second, when a source change arrives while a proposal for the same field still waits to be applied on the source (applying it would overwrite the newer value), at any distance in time. Policies: `source_wins` lets the source's later edit win and holds a later copy edit for review; `latest_wins` compares `occurred_at`, ties going to the event received later; `master_wins` lets the store in the option `svmp_master_site` win and holds the conflict when that store is neither side; `manual` always holds. The filter `svmp_conflict_policy` can change the policy per product and field. Decided conflicts are recorded as `resolved`, held ones as `open`. In a proposal only the conflicting fields are held or dropped, the rest goes on. Held values are applied with `wp svmp conflicts resolve` or `POST admin/conflicts/{id}/resolve`, as a `resolve` apply on the source. `stock.set` conflicts are not detected yet.
- **Not yet built:** read-only synced fields on the destination edit screen (Track U), proposed-change status on the copy ("pending at source"), `stock.set` conflicts and per-field policy overrides.

---

## 4. Field and product rules per destination

### 4.1 What can be set per destination (spec §16)

| Rule | Options |
|---|---|
| Included product types | simple, variable, grouped, external (+ adapter types) |
| Product filters | category, tag, brand, specific products or IDs, SKU pattern, status, stock status, price range, allow-listed meta |
| Field exclusions | any field from the applicability matrix (section 5) |
| Field mapping | rename/map meta keys; map terms, tax classes, shipping classes |
| Inventory model | shared, source-authoritative, independent |
| Price rules | sync or not, multiplier, rounding, currency guard |
| Images | main, gallery, or none |
| Categories and tags | sync, map, or none |
| Attributes and variations | sync all, or only existing terms |
| Field state (proposed) | synced · excluded · **set on create only** [P] (the mapping document's "D" fields, such as `slug`) |

### 4.2 Resolution order

Most specific wins (spec §16):

1. **Product-level setting** (product edit screen, bulk action; `_svmp_exclude` and product overrides)
2. **Relationship override** (for this source → destination pair)
3. **Destination-site defaults** (for everything this store receives)
4. **Network defaults**

At the **same** level, an exclusion beats an inclusion. Across levels, the more specific level wins, so a product-level "sync this field" overrides a destination-level exclusion. (This refines the earlier rule BR-010 "exclusions always override sync rules": it holds within a level.)

The UI labels every value as **Inherited (global)**, **Overridden for this destination** or **Locked by product setting**.

Worked example:

| Level | Setting for field `description` on destination D |
|---|---|
| Network default | synced |
| Destination D default | excluded (D writes its own descriptions) |
| Relationship `A → D` override | — |
| Product P on A | "always sync description" |
| **Result for P on D** | **synced** (product level is most specific) — label "Locked by product setting" |
| **Result for every other product on D** | **excluded** — label "Overridden for this destination" |

Product filters work the same way: a product-level "Don't sync to D" excludes the whole product even if every rule includes it, and a destination filter (for example "category = Outlet only") excludes non-matching products. A product excluded later stays as it is on the destination (BR-013).

### 4.3 Rule evaluation timing

- Rules are evaluated at Hub intake (delivery `pending` or `excluded{rule_id}`) **and again at dispatch** (BR-012). The payload is built at dispatch from the Hub's canonical state, filtered by the rule set active at that moment.
- Each delivery records the rule set version used (BR-014).
- A rule change therefore affects deliveries that have not yet been sent. It never rewrites what a destination has already applied.

### 4.4 Implementation notes [P]

Decisions made while building the resolver (Phase 8):

- **Product-level settings** are stored on the source product as `_svmp_product_rules` (JSON), set with `wp svmp product-rules <id> --set=…` or, later, the product edit screen. They travel to the Hub with the product's events as the canonical-state key `svmp_rules`, which is never sent to destinations. Shape: `{ "excluded": bool, "fields": {…}, "exclude": [...], "destinations": { "<site_id>": { "excluded": bool, "fields": {…}, "exclude": [...] } } }`. The per-store part is more specific than the product-wide part.
- **Product filters and product types** follow "most specific wins" like every other rule: a relationship's `product_filter` replaces the store's, which replaces the network's. They are not combined. Variations follow their parent's eligibility.
- **Fields needed to create a copy** (`type`, `name`) are never fully excluded. An exclusion makes them "set on create only", so a copy can still be created and keeps its local value afterwards.
- **Status** is not synced by default, and new copies use `create_status` (default `draft`). When a rule opts `status` in, the copy starts with the source's status and follows later status changes.
- **Price rounding:** `rounding` of 0.5 or more is an ending (`0.99`: 27.50 → 27.99); below 0.5 it is a step (`0.05`: nearest 0.05). The multiplier is applied first, then `add`, then rounding. Prices are formatted with 2 decimals.
- **Currency guard:** it uses the base currency each store reported at pairing. If the currencies differ and no price rule applies, price and sale fields are omitted and the delivery carries the warning `currency_mismatch`.
- **Rules are read at dispatch.** A delivery the rules exclude ends as `excluded` (final), with the reason in `last_error_message` (for example `site:product_filter` or `inventory_model:independent`). Every applied delivery records `rule_set_version`.
- **Re-including a field** sets `included_since[field]` on each affected relationship. A later payload carries that field only when its last source change is newer than that time, so nothing is back-filled.
- **`attributes.mode = existing_terms_only`:** the store skips attribute taxonomies and terms it does not have, with the warning `attribute_skipped:<taxonomy>`, instead of creating them.
- **CLI:** `wp svmp rules get|set [--site=|--relationship=]`, `wp svmp rules effective <rel_id> [--gpid=]`, and on stores `wp svmp product-rules`.

Additions with the Settings and Relationships screens (0.14.0-beta.1):

- **Named exclusions** (`exclusions` at network, site and relationship scope): a list of `{ id: "exc_…", name, enabled, when, action, fields }`. `when` is a condition tree over `category`, `tag`, `brand`, `product_id`, `sku` (`matches` / `not_matches` with `*` and `?`, at most 64 characters), `status`, `stock_status`, `price`, `type`, `catalog_visibility` and `shipping_class`. The action decides what happens to a matching product: `skip` (not sent, the delivery ends as `excluded` with the exclusion's name), `fields` (sent without the listed fields) or `draft` (sent and kept as a draft: a new copy is created as one, and the source's status never publishes it). Exclusions always win over inclusions at the same level, and the screens show how many products each one matches (`POST admin/rules/exclusions/count`). Products excluded one by one from a store's product page collect in the relationship's exclusion `exc_products` ("Products excluded one by one", a `product_id in` condition).
- **Missing terms:** the `categories`, `tags` and `brands` groups take `missing`: `create` (the store creates the term, keeping the hierarchy), `fail` (the delivery fails with SVMP-E3204 so an admin maps the term) or `skip` (categories fall back to the store's default category; tags and brands are left out). Mapped terms (`mode: "map"`) go through the group's `map` of global term IDs first.
- **`shipping_class_missing`:** `empty` (the default since 0.14.0-beta.5: the copy gets no shipping class and the delivery carries the warning `shipping_class_left_out`) or `fail` (SVMP-E3105, the default before) when the store has no class with the source's slug and no mapping.
- **"Sync this product" on the product edit screen** writes the product-level part of `_svmp_product_rules`: "Don't sync this product" sets `excluded: true`; "Only to selected stores" sets `destinations.<site_id>.excluded: true` for each store left unticked; "To all eligible stores" removes both. The Products list's bulk actions "Don't sync" and "Sync again" do the same for many products.

---

## 5. Field applicability and exclusion semantics

### 5.1 Applicability matrix

The Rules screen shows only fields that apply to the selected product types **and** that have an implemented adapter (spec §16). Legend: **✓** applies · **—** not applicable (not shown) · **P** inherited from or derived by the parent; not a separate rule · **opt** opt-in (off by default; see the mapping document). Every cell is [K]: verify against the WooCommerce data classes for the minimum supported version in Phase 3.

| Field (payload key) | Simple | Variable (parent) | Variation | Grouped | External |
|---|---|---|---|---|---|
| Name (`name`) | ✓ | ✓ | — (generated from parent + attributes) | ✓ | ✓ |
| Slug (`slug`) — set on create | ✓ | ✓ | — | ✓ | ✓ |
| Status (`status`) | ✓ | ✓ | ✓ (enabled / disabled) | ✓ | ✓ |
| Catalog visibility, featured | ✓ | ✓ | — | ✓ | ✓ |
| Menu order | ✓ | ✓ | ✓ | ✓ | ✓ |
| Reviews allowed, purchase note | ✓ | ✓ | — | ✓ | ✓ |
| Description | ✓ | ✓ | ✓ | ✓ | ✓ |
| Short description | ✓ | ✓ | — | ✓ | ✓ |
| SKU | ✓ | ✓ | ✓ | ✓ | ✓ |
| GTIN (`global_unique_id`) | ✓ | ✓ | ✓ | ✓ | ✓ |
| Regular price | ✓ | P (from variations) | ✓ | — | ✓ |
| Sale price + sale dates | ✓ | P | ✓ | — | ✓ |
| Tax status | ✓ | ✓ | P | — | ✓ |
| Tax class | ✓ | ✓ | ✓ (or "same as parent") | — | ✓ |
| Manage stock | ✓ | ✓ (parent-level stock) | ✓ (or `parent`) | — | — |
| Stock quantity | ✓ (inventory model) | ✓ when parent manages stock | ✓ (inventory model) | — | — |
| Stock status | ✓ (unmanaged only) | P | ✓ (unmanaged only) | P | — |
| Backorders, low stock amount | ✓ | ✓ | ✓ | — | — |
| Sold individually | ✓ | ✓ | P | — | — |
| Weight, dimensions | ✓ | ✓ (default for variations) | ✓ (empty = parent) | — | — |
| Shipping class | ✓ | ✓ | ✓ (or "same as parent") | — | — |
| Virtual, downloadable | ✓ | — | ✓ | — | — |
| Download files | opt | — | opt | — | — |
| Download limit / expiry | ✓ | — | ✓ | — | — |
| External URL, button text | — | — | — | — | ✓ |
| Upsells | ✓ | ✓ | — | ✓ | ✓ |
| Cross-sells | ✓ | ✓ | — | — | — |
| Grouped children | — | — | — | ✓ | — |
| Attributes | ✓ (display only) | ✓ (incl. "used for variations") | — | ✓ | ✓ |
| Default attributes | — | ✓ | — | — | — |
| Variation attributes (combination) | — | — | ✓ | — | — |
| Variation structure (create / delete variations) | — | ✓ | — | — | — |
| Categories, tags, brands | ✓ | ✓ | — | ✓ | ✓ |
| Featured image | ✓ | ✓ | ✓ (variation image) | ✓ | ✓ |
| Gallery | ✓ | ✓ | — | ✓ | ✓ |
| Allow-listed meta | opt | opt | opt | opt | opt |

Not synced for any type: reviews, ratings, total sales, date created, active price `_price` (derived), and `_svmp_*` meta (mapping document §3).

Dependencies the UI enforces:

- **Variation structure requires attributes.** If attributes are excluded, the Hub never creates or deletes variations on that destination; variation-level fields still sync to variations that are already linked.
- **Fields needed to create a copy** (`type`, `name`; for variations the attribute combination) cannot be excluded on a relationship that may create products. To keep local names, use `allow_and_keep` or mark the field "set on create only".
- **Sale price needs a regular price.** If `regular_price` is excluded and `sale_price` is synced, the Node applies the sale fields only when the sale price is below the destination's own regular price; otherwise it skips them with warning `sale_not_below_regular` (not a failure) [P].
- **Stock fields follow the inventory model** (section 6), not field exclusions. Under `independent` they are hidden.

### 5.2 Exclusion semantics, guaranteed per field type

Rule: an excluded field is **omitted** from the apply payload. The destination never writes, clears or resets it. Absent never means empty (spec §16). The table says what that means for each kind of field and which test proves it.

| Field type | Examples | When excluded | When synced | Explicit "clear" | Test |
|---|---|---|---|---|---|
| Scalar text | name, purchase note, button text | Key absent; setter never called; stored value unchanged | New value replaces old | Source empty string is sent as `""` only when the source cleared it | TC-FX-01 |
| Rich text | description, short description | Same | Replaced after `wp_kses_post` | `""` | TC-FX-02 |
| Decimal | regular/sale price, weight, dimensions | Same; price rules not evaluated | Replaced (after price rule / unit conversion) | `""` (empty price) | TC-FX-03 |
| Date | sale from / to | Same | Replaced (UTC) | `null` | TC-FX-04 |
| Enum / boolean | status, tax status, backorders, virtual, featured | Same | Replaced | — | TC-FX-05 |
| Reference by slug | tax class, shipping class | Same; no "missing class" error is raised | Mapped, then replaced (E3104 / E3105 when missing) | `""` (Standard / none) | TC-FX-06 |
| Term lists | categories, tags, brands | **Whole list untouched**; WooCommerce's default-category assignment is not triggered | Whole list replaced (full new list, never a partial diff) | `[]` sent only when the source has none; for categories WooCommerce then assigns the destination's default category [K] | TC-FX-07 |
| Product reference lists | upsells, cross-sells, grouped children | Whole list untouched | Whole list replaced; unresolved references dropped with warning `unresolved_ref`, never by clearing | `[]` | TC-FX-08 |
| Media | featured image, gallery, variation image | Attachment IDs untouched; nothing downloaded | Media phase runs; gallery order replaced | `null` / `[]` | TC-FX-09 |
| Attributes | product attributes, default attributes | `_product_attributes` and defaults untouched | Replaced as a set | `[]` | TC-FX-10 |
| Variation-level fields | variation price, stock, SKU, image | **Each variation keeps its local value** | Per variation, per field | as the field type | TC-FX-11 |
| Variation structure | variations added/removed | No variation created or deleted on the destination | `variation.created` / `variation.deleted` applied; deletion **only** through `variation.deleted` events, never inferred from a missing list entry | — | TC-FX-12 |
| Allow-listed meta | `_my_plugin_key` | Key untouched | Value replaced | Deletion only through an explicit `meta_deleted: [key]` marker, never because the key is absent [P] | TC-FX-13 |
| Stock (inventory model) | quantity, stock events | Under `independent`: no stock field or event is applied | Shared: deltas and sets; snapshot quantity only on create or initial link (spec §5.3 rule 3) | — | TC-FX-14 |
| Set on create only | slug | Written when the copy is created; omitted from every later payload | — | — | TC-FX-15 |
| Status vs lifecycle | status excluded, source trashed | Status untouched by snapshots; trash/delete still follow the **deletion policy**, which is a separate rule | — | — | TC-FX-16 |

How the guarantee is implemented (developers):

- **Hub:** builds every apply payload at dispatch time from `svmp_product_state` as *fields whose source version is newer than the destination's applied version, filtered by the destination's resolved rules* (spec §5.3 rule 1, §17.4). Excluded keys are never added. There is no "full snapshot then strip" step on the Node.
- **Node:** applies only keys present in the payload. Missing keys are not defaulted. The adapter calls a setter only for present keys and never calls `set_props()` with a full array built from defaults.
- **Create:** on create, excluded fields stay at WooCommerce's defaults for a new product; this is the only time "never written" leaves a default value.
- **Reconcile and full snapshots** (new destination, `field_hashes` mismatch, reconcile request) send the *full eligible* field set: still filtered by the rules, so exclusions hold there too.

---

## 6. Inventory and pricing per destination

### 6.1 Inventory models

| Model | Stock events that apply | Snapshot `stock_quantity` | Use when |
|---|---|---|---|
| **Shared** (default) | `stock.adjusted` deltas from every store; `stock.set` from any store (conflict policy) | Only on create and initial link: sets the baseline together with `_svmp_stock_seq` | All stores sell the same physical stock |
| **Source-authoritative** | `stock.set` from the source only | Applied | One store (or its ERP) is the stock master; copies may oversell between updates |
| **Independent** | none | never | Each store has its own warehouse |

Rules that hold in every model: stock applies only to items with *Manage stock* on (spec §5.3 rule 3); `stock_status` and backorders follow field rules; stock is never written to a copy with `manage_stock = false` (BR-025).

The inventory model can differ per destination. Example: A, B, C share stock; D (marketplace with its own warehouse) is `independent`. D's sales then do not reduce A, B or C, and A's sales do not reduce D.

Changing a destination's model is an overwrite-risk change (section 7).

### 6.2 Prices

| Setting | Effect |
|---|---|
| Sync prices: off | Price fields excluded; destination keeps its prices (section 5.2 semantics) |
| Multiplier, add, rounding | Applied on the Hub side of the rule before dispatch; the sale price is clamped below the regular price after rounding, else dropped with a warning (mapping document §6.2) |
| Currency guard | If source and destination base currencies differ and no price rule exists, the Hub omits price fields and warns `currency_mismatch`; on create the copy is created as Draft with empty prices (mapping document §6.1) |

Price rules are deterministic formulas, never exchange rates. A price rule change is an overwrite-risk change.

---

## 7. Overwrite warnings, previews and re-including fields

### 7.1 Changes that require confirmation

The UI shows a confirmation with counts **before** saving any change that could overwrite existing destination data (spec §15):

| Change | What could be overwritten | Count shown |
|---|---|---|
| Excluded → synced (re-include) | Nothing immediately (7.3). Later source changes of that field. | Copies in scope; "0 copies change now" |
| "Apply to existing copies" for a field | The field on every copy in scope | Copies in scope + sampled differences |
| `one_way` → `two_way`, or adding a field to `incoming_fields` | The source and every copy, when the destination next edits that field | Copies in scope; currently modified copies of that field |
| `two_way` → `one_way`, or removing an incoming field | Destination edits in flight become E2010 / Drift | Proposals currently pending |
| `allow_and_keep` → `protect_excluded_only` or `allow_until_next_change` | Locally kept values, at the next source change of each field | Copies with `_svmp_modified_fields` entries, by field |
| Inventory model change | Stock on the destination (a reconcile follows) | Linked stock items |
| Price rule change | Prices on copies at their next price change (or now, with "Apply to existing copies") | Copies in scope |
| Product filter widened | New copies may be created | Products newly in scope |
| Relationship `paused`/`draft` → `active` | Queued deliveries drain | Queued deliveries |

### 7.2 Preview (dry run)

- Counts of copies in scope are exact (from `svmp_map`).
- Field-level differences are fetched live from a sample of up to 200 copies through `GET /node/product/{id}/snapshot` and compared with the Hub's canonical state [P].
- A full difference report runs as a job of type `apply_rules` in dry-run mode (spec §17.1) and is downloadable as CSV [P].
- Nothing is written during a preview.

### 7.3 Re-including a field: no automatic back-fill

Re-including a field never back-fills existing copies by itself (spec §16):

1. From the moment of re-inclusion, **future** source changes of that field flow to the destination.
2. A value that changed while the field was excluded is **not** sent, even if an unrelated change to the product triggers a delivery. The Hub records `included_since` per (relationship, field) and sends the field only if it changed after that point [P: needs a per-field change timestamp next to `field_versions` in `svmp_product_state`; to be added in `data-model.md`].
3. To align existing copies, the admin runs **Apply to existing copies**: a dry-run preview (7.2), then an explicit bulk job of type `apply_rules` at bulk priority (spec §17, §18.3).

Excluding a field takes effect for every delivery not yet dispatched (rules are re-checked at dispatch).

---

## 8. Worked configurations

### 8.1 Franchise network, one master catalogue

- Relationships `A → B`, `A → C`, `A → D`: all `one_way`, `protect_excluded_only`.
- Network default: everything synced; inventory shared.
- Destination defaults on B, C, D: exclude `menu_order` and `featured` (merchandising stays local).
- Result: franchise staff can reorder and feature products; every other synced field is read-only on their edit screens. A franchise store's sale reduces stock everywhere.

### 8.2 Regional stores with their own prices

- `A → EU`, `A → UK`: `one_way`.
- EU: price rule ×1.00, rounding `.00`, currency guard on (same currency).
- UK: prices excluded (different currency, GBP), inventory `independent` (UK warehouse).
- Result: UK prices are never touched and no stock travels between A and UK. Re-enabling price sync for UK later would require a price rule (currency guard) and "Apply to existing copies".

### 8.3 Outlet with network-wide price authority

- `A → OUT`: `two_way`, `incoming_fields` = regular price, sale price, sale dates; conflict policy `source_wins`, window 30 s.
- `A → B`: `one_way`.
- OUT's manager lowers a price: A applies it and emits v+1; B receives it at the same time as every other copy. If A's merchandiser changed the same price within 30 s, the conflict rule decides (spec §8); with `source_wins` and A's edit later, A wins and OUT's proposal is recorded as the loser.

### 8.4 Two stores that each own their products

- `A → B` and `B → A`, both `one_way`.
- Each store's own products appear on the other as copies; each store keeps full control of its own. No product has two writers. Under shared stock, both stores' sales reduce both stores' stock.

### 8.5 Marketplace with local copywriting

- `A → M`: `one_way`, `allow_and_keep`; M excludes `slug` (set on create only) and categories (mapped to M's tree with "map").
- M's editors rewrite descriptions; those products show "Modified copy" and stop receiving A's description changes. Other fields keep syncing.

---

## 9. Admin checklist before activating a relationship

1. Create it as `draft`.
2. Choose mode; for `two_way`, add only the fields that must flow back.
3. Choose `local_edit_policy` (section 3.3) and conflict policy.
4. Set product types and filters, field exclusions, inventory model, price rules, images, taxonomy mode.
5. Run the dry-run preview (section 7.2) and read the counts.
6. Set to `active` and start the **initial sync job** (operations guide). Changes on the source during the job flow as realtime updates (spec §17.3).

---

## 10. Acceptance tests

IDs reserved for `docs/testing/test-cases.md`. Each test runs on a Hub + 3 Nodes (A source, B and C destinations) unless stated. "Unchanged" means: value, `post_modified`, and no save hook fired for that field on the destination.

### 10.1 Field exclusion (TC-FX-*)

| ID | Setup | Action | Expected |
|---|---|---|---|
| TC-FX-01 | B excludes `name`; B's copy has a local name | Change name and price on A | B: price updated, name unchanged; payload to B has no `name` key |
| TC-FX-02 | B excludes `description` | Clear the description on A | B's description unchanged (not emptied) |
| TC-FX-03 | B excludes `regular_price`; price rule ×1.2 on B | Change regular price on A | B's regular price unchanged; price rule not evaluated |
| TC-FX-04 | B excludes sale price group | Schedule a sale on A | B: sale price and both dates unchanged |
| TC-FX-05 | B excludes `status` | Set A's product to Draft | B's copy stays Published |
| TC-FX-06 | B excludes `tax_class`; class "reduced" missing on B | Set A's tax class to "reduced" | B unchanged; no E3104 |
| TC-FX-07 | B excludes categories; B's copy has local categories X, Y | Change A's categories; remove all categories on A | B keeps X, Y in both cases; default category not assigned |
| TC-FX-08 | B excludes upsells | Change A's upsells | B's upsells unchanged; unresolved refs on included lists dropped with warning, never cleared |
| TC-FX-09 | B images = none | Replace A's featured image and gallery | No download on B; B's images unchanged; delivery `succeeded` (not `partial`) |
| TC-FX-10 | B excludes attributes (simple product) | Change A's attributes | B's attributes unchanged |
| TC-FX-11 | Variable product; B excludes variation `regular_price` | Change price of 2 of 6 variations on A | All 6 variations on B keep their local prices; other variation fields update |
| TC-FX-12 | B excludes attributes (so variation structure is off) | Add and delete a variation on A | No variation created or deleted on B; linked variations still get included field updates |
| TC-FX-13 | Meta key `_k` allow-listed for C only | Change `_k` on A; delete `_k` on A | C updated, then deleted via `meta_deleted`; B's `_k` unchanged throughout |
| TC-FX-14 | B inventory `independent` | Sell 2 on A; set stock 50 on A | B's stock unchanged; no stock deliveries to B |
| TC-FX-15 | B `slug` set on create only | Create product on A; rename slug on A | B created with A's slug; later slug change not applied |
| TC-FX-16 | B excludes `status`; deletion policy `draft` | Trash product on A | B's copy becomes Draft (deletion policy), status field rule not involved |
| TC-FX-17 | Full snapshot path: B has no applied version (new destination) with exclusions | Initial sync | Full eligible set sent, still without excluded keys |
| TC-FX-18 | Self-healing path: corrupt Hub state so `field_hashes` mismatch | Next change on A | Hub requests full snapshot from A; payload to B still omits excluded fields |
| TC-FX-19 | Re-include `description` for B after A changed it while excluded | Change only `name` on A | B receives `name` only (no back-fill); "Apply to existing copies" job then updates descriptions after preview |
| TC-FX-20 | Exclude `description` for B while a delivery to B is `pending` | Let the lane drain | Delivered payload has no `description` (rules re-checked at dispatch) |
| TC-FX-21 | Rule precedence: B excludes `description`; product P has product-level "sync description" | Change description of P and of Q on A | P updated on B ("Locked by product setting"); Q unchanged |
| TC-FX-22 | Applicability: Rules screen with only External selected | Open field list | Stock, shipping, variation and grouped fields not shown |

### 10.2 Modes and local edits (TC-MODE-*)

| ID | Setup | Action | Expected |
|---|---|---|---|
| TC-MODE-01 | `A → B` one-way, `protect_excluded_only` | Open B's product edit screen | Synced fields read-only with note; excluded fields editable |
| TC-MODE-02 | as 01 | Change name on B through `wc/v3` REST | No product event leaves B; `_svmp_modified_fields` contains `name`; copy shows Drift; A and C unchanged |
| TC-MODE-03 | as 02 | Change name on A | B overwritten with A's name; Drift cleared |
| TC-MODE-04 | as 01, B's rule cache stale (mode was two-way with `name` incoming a moment ago) | Edit name on B | Event reaches Hub, rejected **E2010**; not retried, not in Failures (`needs_admin` count unchanged); logged; copy Drift |
| TC-MODE-05 | `allow_and_keep` | Edit description on B; then change description on A twice | B keeps its text; both A changes skipped for that field on B; status "Modified copy" |
| TC-MODE-06 | as 05 | "Reset to source" on B | Field removed from `_svmp_modified_fields`; reconcile delivery restores A's description |
| TC-MODE-07 | `allow_until_next_change` | Edit price on B; change price on A | B keeps its value until A's change, then takes A's value |
| TC-MODE-08 | `A → C` two-way, incoming `regular_price` | Change regular price on C | Proposed change → A applies, emits v+1 → B and C receive v+1; C's apply is a no-op (no save hooks); no further events (no loop) |
| TC-MODE-09 | as 08 | Change `name` on C | E2010 path (not in `incoming_fields`); A unchanged |
| TC-MODE-10 | as 08, A offline | Change price on C | Proposal `held` in A's lane; B unchanged; after A returns: A applies, v+1 fans out |
| TC-MODE-11 | as 08, policy `source_wins` | Change price on C at t, on A at t+5 s | Conflict detected; A's later edit wins; C's value stored in `svmp_conflicts`; all stores end with A's value |
| TC-MODE-12 | as 08, source edit older | Change price on A at t, on C at t+5 s | Held for review (spec §8) |
| TC-MODE-13 | `A → B` one-way only | Create a new product on B | Product stays on B only (B is its source); nothing sent to A |
| TC-MODE-14 | `A → B` and `B → A` one-way | Create products on A and on B | Each appears on the other as a copy; each has exactly one source |
| TC-MODE-15 | Shared stock, one-way `A → B` | Sell 2 on B | `stock.adjusted −2` reaches A and C regardless of mode |
| TC-MODE-16 | No relationship `A → C` | Change product on A | No delivery created for C |
| TC-MODE-17 | Relationship `paused` | Change product on A; resume | Deliveries `paused`, then drained in order; nothing lost |
| TC-MODE-18 | Switch `A → B` one-way → two-way with `name` | Save | Confirmation with counts shown before save; audited |
| TC-MODE-19 | Switch `allow_and_keep` → `protect_excluded_only` with 40 modified copies | Save | Confirmation names "40 copies with locally kept values"; nothing overwritten until the source changes those fields |
