# WooCommerce Product Mapping

- **Version:** 0.2-draft (aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Awaiting owner approval.
- **Binding source:** `docs/architecture/canonical-spec.md` v1.2 (the "spec"). Related: `docs/architecture/data-model.md`, `docs/architecture/sync-modes-and-field-rules.md` (relationships, local edit policies, field applicability and exclusion semantics; the "rules guide").

This document defines, field by field, how WooCommerce product data is read on the source website, carried in events as **field deltas** (spec §5.2, §5.3 rule 1), held in the Hub's canonical state (spec §17.4), and written on a destination through WooCommerce CRUD (spec §6.5). It also covers product types, stock semantics, currency, taxonomy mapping, deletion, the apply algorithm and WooCommerce behaviours that affect sync.

**Labels.** **[V]** verified via official/code-reference sources (see [Sources](#13-sources)); **[K]** working knowledge, re-verify against the WooCommerce code reference in Phase 3; **[P]** our proposal. Compatibility statements apply only to the targets in spec §3 (WooCommerce 10.8 – 11.x, classic product editor) and only once the test matrix confirms them. **No claim of compatibility is made for third-party plugins** beyond what is stated here.

---

## 1. Conventions

### 1.1 Default codes and how they map to v1.2

Spec v1.2 replaces the earlier per-field "Controlled by / Local edits" settings with **relationships** (spec §15): the mode (`one_way` / `two_way` with `incoming_fields`) and the `local_edit_policy` are set per relationship, and field inclusion/exclusion per destination (spec §16). The short codes in §3 are kept as **recommended defaults** and map as follows:

| Code | v1.2 meaning |
|---|---|
| **SO** | Synced by default. Local edits follow the relationship's `local_edit_policy`. |
| **SA** | Synced by default; a field stores commonly curate locally. Recommended candidate for a per-field `allow_and_keep` override or for exclusion per destination [P: per-field policy overrides need owner confirmation, rules guide §3.3]. |
| **SL** | Synced by default; identity- or structure-critical. Never a candidate for `allow_*` overrides or `incoming_fields`. |
| **C** | Retired. Use a `two_way` relationship with the field in `incoming_fields`; conflicts per spec §8. Eligible fields: SO and SA fields that are not structural (prices, sale dates, descriptions, menu order, …) [P]. |
| **D** | Excluded for existing copies; **set on create only** where stated. |
| **X** | Excluded by default (opt-in), with caveats. |

Exclusion semantics for every code: an excluded field is **omitted** from the payload and never written, cleared or reset on the destination (spec §16; rules guide §5.2). Which fields apply to which product type: rules guide §5.1.

Original vocabulary (kept for reference):

| Code | Sync | Controlled by | Local edits on copies | Effect on a copy |
|---|---|---|---|---|
| **SO** | on | Source | Overwrite | Source value always applied. A local edit is overwritten by the next source change. |
| **SA** | on | Source | Allowed | Source value applied unless the field is listed in `_svmp_modified_fields`; a local edit marks the copy "Modified copy" and is kept. |
| **SL** | on | Source | Locked | Source value applied; the copy's edit screen shows the field read-only (best effort, classic editor only) and an edit made anyway is reverted on next apply. |
| **C** | on | Conflict policy | — | Any site may change it; the Hub applies the conflict policy (spec §8). |
| **D** | off | — | — | Destination-owned: never sent to existing copies. **Set on create** where stated. |
| **X** | off (opt-in) | — | — | Not synced unless an admin enables it; extra caveats apply. |

"On create" means the value is written only when the Node creates the copy (`product.created` / `variation.created`, or the first delivery to a new destination).

### 1.2 Payload rules

- Payload keys are **snake_case and equal to the WooCommerce REST v3 property name** wherever one exists, so that admins and support can reason in one vocabulary [P]. Deviations are listed in the table.
- Cross-site references never carry local IDs. Products, variations, media and terms are referenced by global IDs (`gp_`, `gv_`, `gm_`, `gt_`, spec §4). Tax classes and shipping classes are referenced by **slug**.
- **Store → Hub (implementation decision, Phase 5).** Events and snapshots from the source keep references in the source's own terms: `upsell_ids`, `cross_sell_ids`, `grouped_ids` and `variations` as source local IDs; terms as `{term_id, slug, name, parent}`; media as `{source_id, sha256, src, filename, mime, bytes, alt, title, caption, description}`. The Hub stores them unchanged in `svmp_product_state`, so the source's `field_hashes` can be verified exactly, and translates them to global IDs (`upsell_gpids`, `gt_`, `gm_`) and destination local IDs (`refs`) when it builds an apply request. The keys in §3 marked `…_gpids` / `gtid` / `gmid` describe that Hub → destination payload.
- **Not fields.** `stock_quantity` never appears in `fields` (stock travels in stock events, spec §5.3 rule 3); the full snapshot carries it in `stock`. `stock_status` is a field only while stock is not managed, because WooCommerce derives it from the quantity otherwise. Media fields are hashed by identity only (`source_id`, `sha256`), so editing an image's alt text does not mark every product using it as changed.
- Dates are ISO-8601 UTC strings (`2026-10-16T14:31:20Z`) or `null`; the apply side converts to a UTC timestamp before calling the setter (CRUD setters treat integers as UTC timestamps [K]).
- Decimals (prices, weight, dimensions) are strings, as WooCommerce stores them, never floats.
- Booleans are JSON booleans; the apply side passes them to setters that accept `wc_string_to_bool()` values [K].
- **Deltas, not full snapshots** (spec §5.3 rule 1): a source event carries the values of changed fields only, plus `field_hashes` (sha256 per sync-eligible field of its current state). The Hub merges them into `svmp_product_state` and requests a full snapshot (`GET /node/product/{id}/snapshot`) when hashes disagree.
- **Per-destination payload:** built by the Hub at dispatch: fields changed after that destination's applied version, filtered by its resolved rules. A destination with no applied version (create, initial sync) or a reconcile receives the **full eligible set**, still filtered.
- **Absent never means empty.** A key not in the payload is not touched. A source that really cleared a value sends the explicit empty value (`""`, `null`, `[]`) for that field, and only if the field is included for that destination.
- **List fields** (categories, tags, brands, gallery, upsells, cross-sells, grouped children, attributes) are always sent as the complete new list when they change; never as partial diffs.
- **No-op suppression:** the Node compares each value with `_svmp_hash` and skips unchanged fields.
- **Size limit:** an event larger than 1 MB after gzip (for example a huge description or meta value) is not sent; the product is excluded with reason **SVMP-E3106** (spec §11).

### 1.3 Sanitization baseline (spec §9)

| Kind | Function |
|---|---|
| Plain text (name, button text, purchase note, alt text, captions) | `wc_clean()` (purchase note: `wp_kses_post()`, it allows simple HTML in WooCommerce [K]) |
| Rich text (description, short description, variation description) | `wp_kses_post()` |
| Prices, weight, dimensions | `wc_format_decimal()`; reject negative values |
| Integers (stock, limits, menu order) | `absint()` / `intval()` with range checks (stock may be negative under backorders, so `intval()`) |
| Slugs | `sanitize_title()` |
| URLs | `esc_url_raw()` + scheme allow-list (`http`, `https`) |
| Enums | strict `in_array( $v, $allowed, true )` |

Validation failures return `SVMP-E3101` (invalid field) or `SVMP-E3102` (missing required field) with the payload key in the message (spec §11).

---

## 2. Product type support matrix (v1)

| Type | Slug | Class | v1 status | Notes |
|---|---|---|---|---|
| Simple | `simple` | `WC_Product_Simple` | **Supported** | Includes virtual and downloadable variants. |
| Variable | `variable` | `WC_Product_Variable` | **Supported** | Parent via `product.*` events; each variation via `variation.*` events with its own GVID and version (spec §5.1, §5.3). |
| Variation | `variation` | `WC_Product_Variation` | **Supported** (child) | Never synced standalone; requires a mapped parent (else E3301). |
| Grouped | `grouped` | `WC_Product_Grouped` | **Supported** | Children referenced by GPID; children must be synced products themselves. |
| External / Affiliate | `external` | `WC_Product_External` | **Supported** | No stock, no shipping. |
| Subscription / variable subscription (WooCommerce Subscriptions) | `subscription`, `variable-subscription` [K] | extension | **Unsupported** | Excluded with `SVMP-E3103` unless an adapter is registered. |
| Product Bundles | `bundle` [K] | extension | **Unsupported** | Same. |
| Composite Products | `composite` [K] | extension | **Unsupported** | Same. |
| Bookings | `booking` [K] | extension | **Unsupported** | Same; availability/resources are not product fields. |
| Gift cards | WooCommerce Gift Cards flags a simple/variable product with meta rather than a separate type [K]; other plugins register their own type | extension | **Unsupported** | Detected by registered detectors (type slug **or** a known meta flag) so a "simple" gift card is not silently synced as a plain product [P]. |
| Any other type | — | — | **Unsupported** | Same. |

**Exclusion mechanics (spec §5.3 rule 6).**
1. Each Node reports in its heartbeat the product types it can **apply** (core types + adapter types) [P].
2. Unsupported types are **excluded up front** with a reason (`unsupported_type`); they are not failures. The Hub shows them as "Excluded — unsupported type" and initial sync jobs count them in `skipped_by_reason`.
3. E3103 is used only when a **linked** product's type changes to an unsupported one, or a destination unexpectedly cannot apply the type (e.g. an extension was deactivated there) → `needs_admin`.

**Adapter extension point [P].** Filter `svmp_product_type_adapters` returns `array<string $type, class-string>` where each class implements `Product_Type_Adapter`:

```php
interface Product_Type_Adapter {
    public function type(): string;                                   // e.g. 'bundle'
    public function export( WC_Product $product ): array;            // extra snapshot keys under "ext"
    public function fields(): array;                                  // field keys for the Rules screen
    public function apply( WC_Product $product, array $ext, ApplyContext $ctx ): void; // before save()
    public function after_save( WC_Product $product, array $ext, ApplyContext $ctx ): void;
}
```

A type is supported on a lane only if **both** the source and the destination have the adapter.

---

## 3. Field-by-field mapping

Columns: **Field** · **WC getter / setter** · **REST v3** · **Payload key** · **Default** (§1.1) · **Apply method** · **Validation / sanitization** · **Notes**. Getters/setters are on `WC_Product` unless noted; they are [K] unless marked otherwise. REST names are from the v3 products schema [K] unless marked [V].

### 3.1 Identity and lifecycle

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Product type | `get_type()`; set by class choice | `type` | `type` | SL | Class chosen by `WC_Product_Factory::get_product_classname()` [V] | Enum of supported types (§2) | Type changes: §4. |
| Name | `get_name()` / `set_name()` | `name` | `name` | SO | `set_name()` | `wc_clean()`; required, non-empty (E3102) | Translation sites may set SA. |
| Slug | `get_slug()` / `set_slug()` | `slug` | `slug` | **D, set on create** | Create: `set_slug( sanitize_title( $slug ) )`; update: not applied | `sanitize_title()` | Destination keeps its own slug on update (permalinks, SEO, translations). On create, WordPress makes it unique (`wp_unique_post_slug()` appends `-2`, …) [K]; the resulting slug is reported back as a warning if it differs. |
| Status | `get_status()` / `set_status()` | `status` | `status` | SA | `set_status()` | Enum `publish`, `draft`, `pending`, `private`. `future` is mapped to `draft` with a warning [P]. `trash` is never set through this field (lifecycle events, §8). | Exclusion rules can force "keep as Draft" on create (Rules screen). |
| Catalog visibility | `get_catalog_visibility()` / `set_catalog_visibility()` | `catalog_visibility` | `catalog_visibility` | SO | setter | Enum `visible`, `catalog`, `search`, `hidden` | Stored as `product_visibility` terms by the data store [K]. |
| Featured | `get_featured()` / `set_featured()` | `featured` | `featured` | SA | setter | bool | Stored as `product_visibility` term `featured` [K]. |
| Menu order | `get_menu_order()` / `set_menu_order()` | `menu_order` | `menu_order` | SA | setter | `intval()` | Sort order is often curated per store. |
| Reviews allowed | `get_reviews_allowed()` / `set_reviews_allowed()` | `reviews_allowed` | `reviews_allowed` | SA | setter | bool | Reviews, ratings (`average_rating`, `rating_count`) and `total_sales` are per store and **never** synced. |
| Purchase note | `get_purchase_note()` / `set_purchase_note()` | `purchase_note` | `purchase_note` | SO | setter | `wp_kses_post()` | Shown in order emails. |
| Date created | `get_date_created()` | `date_created_gmt` | — | not synced | — | — | Destination keeps its own creation date. Scheduling (`future`) is not synced (see Status). |
| Sync identity | meta `_svmp_*` | — | envelope `gpid`, `version` | — | `update_meta_data()` before `save()` | — | Spec §4; never part of `meta_data`. |

### 3.2 Content

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Description | `get_description()` / `set_description()` | `description` | `description` | SA | setter | `wp_kses_post()` | Shortcodes and block markup are carried as text; they render only if the destination has the same blocks/shortcodes installed. Content is also filtered by core kses on save when the request user lacks `unfiltered_html` [K] (see §11.12). Embedded image URLs still point at the source site; v1 does not rewrite in-content media [P]. |
| Short description | `get_short_description()` / `set_short_description()` | `short_description` | `short_description` | SA | setter | `wp_kses_post()` | Same notes. |

### 3.3 Identifiers

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| SKU | `get_sku()` / `set_sku()` | `sku` | `sku` | SL | Pre-check `wc_product_has_unique_sku( $local_id, $sku )` [V], then `set_sku()` | `wc_clean()`, `trim()`; empty allowed | If the SKU is held by an **unlinked** local product → `SVMP-E3001` (409, `needs_admin`; the admin can "Link" from the failure). If held by a product linked to another GPID → `SVMP-E3002`. `set_sku()` also throws `WC_Data_Exception` on duplicates [K]; caught and mapped the same way. The check is filterable on the destination (`wc_product_pre_has_unique_sku` and `wc_product_has_unique_sku` filters exist [V]); stores that allow duplicate SKUs through those filters are supported as-is. SKU is the initial-linking key (spec §4). |
| GTIN / UPC / EAN / ISBN | `get_global_unique_id()` / `set_global_unique_id()` [V] | `global_unique_id` [V] | `global_unique_id` | SL | Pre-check `wc_product_has_global_unique_id()` [K], then setter | `wc_clean()`; digits/hyphens; setter rejects invalid or duplicate values [V] | Core field stored as `_global_unique_id` meta for all product types including variations [V]. The setter appears in the WC 9.1.0 code reference and the field shipped to stores with 9.2 [V/K]; our minimum (10.8) always has it. Duplicate → `SVMP-E3101` with a "duplicate GTIN" message [P] (no dedicated code in spec §11). |

### 3.4 Pricing

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Regular price | `get_regular_price()` / `set_regular_price()` | `regular_price` | `regular_price` | SL | setter (after price rule, §6) | `wc_format_decimal()`; ≥ 0 or empty | Not applied to `variable` / `grouped` parents (their prices come from children, §11.1). |
| Sale price | `get_sale_price()` / `set_sale_price()` | `sale_price` | `sale_price` | SA | setter | `wc_format_decimal()`; empty or < regular price (else E3101) | Each store may run its own promotions (mockup default "Allowed"). |
| Sale from / to | `get_date_on_sale_from()` / `set_date_on_sale_from()`; `…_to` | `date_on_sale_from_gmt`, `date_on_sale_to_gmt` [V: `date_on_sale_from` + `_gmt` variant] | `date_on_sale_from_gmt`, `date_on_sale_to_gmt` | SA (with sale price as one group) | `set_date_on_sale_from( $ts )` with UTC timestamp | ISO-8601 UTC or null; `to` ≥ `from` | Use the `_gmt` form so time zones differ safely between sites. The admin form rounds "to" to 23:59:59 local time; CRUD does not, so we pass the exact instant [K]. Sale price, from and to are one ownership group: a local edit to any marks all three modified [P]. |
| Active price | `get_price()` / `set_price()` | `price` | — (not synced) | — | derived | — | `_price` is derived by the data store from regular/sale/schedule on save, and by the daily scheduled-sales cron [K]. Never set directly. |

### 3.5 Tax

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Tax status | `get_tax_status()` / `set_tax_status()` | `tax_status` | `tax_status` | SO | setter | Enum `taxable`, `shipping`, `none` | |
| Tax class | `get_tax_class()` / `set_tax_class()` | `tax_class` | `tax_class` | SO | Map by slug (§7.1), then setter | Slug must exist on destination (`WC_Tax::get_tax_class_slugs()` [K]) or be `''` (Standard); variations also accept `parent` [K] | Missing → `SVMP-E3104` (spec §11). Not auto-created: tax classes need rates. |

### 3.6 Inventory

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Manage stock | `get_manage_stock()` / `set_manage_stock()` | `manage_stock` | `manage_stock` | SO | setter | bool; variations may report `parent` [K] | Under the **independent** model this is D. |
| Stock quantity | `get_stock_quantity()` / `set_stock_quantity()` | `stock_quantity` | `stock_quantity` | by inventory model (§5) | **Not** by the setter on updates. Create and initial link: setter, which sets the **baseline** together with `_svmp_stock_seq`. Stock events: `wc_update_product_stock()` [V] | `intval()`; null when not managed | See §5. After create/link, product events never overwrite stock under the shared model (spec §5.3 rule 3; M-01 resolved). |
| Stock status | `get_stock_status()` / `set_stock_status()` | `stock_status` | `stock_status` | by inventory model (§5) | Only when `manage_stock = false`: setter. Ignored when stock is managed | Enum `instock`, `outofstock`, `onbackorder` (+ any registered via `woocommerce_product_stock_status_options` [K]) | When stock is managed, WooCommerce derives the status from quantity, backorders and the "out of stock threshold" on save [V]; setting it is pointless. |
| Backorders | `get_backorders()` / `set_backorders()` | `backorders` | `backorders` | SO | setter | Enum `no`, `notify`, `yes` | Reset to `no` by WooCommerce when stock is not managed [V]. |
| Low stock amount | `get_low_stock_amount()` / `set_low_stock_amount()` | `low_stock_amount` [K] | `low_stock_amount` | SA | setter | `absint()` or empty (store default) | Cleared by WooCommerce when stock is not managed [V]. |
| Sold individually | `get_sold_individually()` / `set_sold_individually()` | `sold_individually` | `sold_individually` | SO | setter | bool | |

### 3.7 Shipping

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Weight | `get_weight()` / `set_weight()` | `weight` | `weight` | SA | Unit conversion (§6.3), then setter | `wc_format_decimal()`, ≥ 0 or empty | |
| Length / width / height | `get_length()` / `set_length()`, `…width`, `…height` | `dimensions.length`, `.width`, `.height` | `dimensions` `{length,width,height}` | SA (one group) | Unit conversion, then setters | as weight | |
| Shipping class | `get_shipping_class_id()` / `set_shipping_class_id()` | `shipping_class` (slug), `shipping_class_id` | `shipping_class` (slug) | SO | Map slug → `product_shipping_class` term ID on destination (§7.2), setter | Slug must exist or be `''` | Missing → `SVMP-E3105`. Not auto-created (costs live in shipping zones). Variation `''`/0 = "Same as parent" [K]. |
| Virtual | `get_virtual()` / `set_virtual()` | `virtual` | `virtual` | SO | setter | bool | Virtual products hide shipping fields; values are still synced for consistency. |

### 3.8 Linked products and structure

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Upsells | `get_upsell_ids()` / `set_upsell_ids()` | `upsell_ids` | `upsell_gpids` | SA | Hub resolves GPIDs → destination local IDs at dispatch (`refs` map, §9.1); Node calls setter with resolved IDs | Each must be a `gp_` ID | Unresolvable references (not synced to that site, excluded) are dropped with warning `unresolved_ref`; the Hub re-dispatches the referencing product when the target later appears there [P]. |
| Cross-sells | `get_cross_sell_ids()` / `set_cross_sell_ids()` | `cross_sell_ids` | `cross_sell_gpids` | SA | same | same | |
| Grouped children | `WC_Product_Grouped::get_children()` / `set_children()` | `grouped_products` | `grouped_gpids` | SO | same resolution; setter on the grouped product | `gp_` IDs, types simple/external/variable | The relation lives on the **grouped** product, not on the child [K]. `parent_id` on non-variation products is not used for grouping and is not synced. |
| Variation list | `WC_Product_Variable::get_children()` | `variations` | `variation_gvids` (ordered) | SO | Not applied directly. Drives `menu_order` only. Variations are deleted **only** by `variation.deleted` events, never because a GVID is missing from a list (excluded variations or a partial payload must not delete anything) | `gv_` IDs | Variation data travels in `variation.*` events. Variation structure (create/delete) requires attributes to be included for the destination (rules guide §5.1). |
| Parent of variation | `WC_Product_Variation::get_parent_id()` / `set_parent_id()` | `parent_id` (variation) | envelope of `variation.*`: `parent_gpid` [P] | SL | Resolve parent GPID → local ID; else `SVMP-E3301` | `gp_` ID | See data-model issue I-03 on ordering. |

### 3.9 Attributes

**Storage facts.** A product's attributes are `WC_Product_Attribute` objects stored in the `_product_attributes` post meta; an attribute with ID 0 is a local (custom) attribute and a non-zero ID is a global (`pa_*`) attribute taxonomy; options are term IDs for global attributes and strings for local ones; each has `position`, `visible` and `variation` flags [V]. Variation values are stored as `attribute_{name}` meta on the variation and set with `WC_Product_Variation::set_attributes()` as name ⇒ value pairs (prefix removed) [V].

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Attributes | `get_attributes()` / `set_attributes( WC_Product_Attribute[] )` [V] | `attributes[] {id,name,position,visible,variation,options}` | `attributes[]` (see below) | SO | Build `WC_Product_Attribute` objects: `set_id()`, `set_name()`, `set_options()`, `set_position()`, `set_visible()`, `set_variation()` [V]; then `set_attributes()` | Name ≤ 200 chars; local option values `wc_clean()`; global options must map to terms | Global attribute taxonomy missing on destination: auto-create with `wc_create_attribute()` and `register_taxonomy()` in the same request (§11.8), unless "create missing attributes" is off → `SVMP-E3201`. Global term missing: auto-create via `wp_insert_term()` unless off → `SVMP-E3204`. |
| Default attributes | `get_default_attributes()` / `set_default_attributes( array )` | `default_attributes[] {id,name,option}` | `default_attributes[] {attribute, value}` | SO | Translate each to destination `{taxonomy or sanitized name ⇒ term slug or value}`, setter | Must reference an attribute with `variation = true` | Variable products only. |

`attributes[]` payload element [P] (comments for explanation only):

```jsonc
{
  "is_taxonomy": true,
  "attribute_gtid": "gt_01JA…",          // global attribute taxonomy identity (svmp_term_map, taxonomy 'wc_attribute')
  "taxonomy": "pa_color",                 // source taxonomy name, used for slug-matching on first link
  "label": "Color",
  "name": "pa_color",
  "options": [ { "gtid": "gt_01JB…", "slug": "red", "name": "Red" } ],
  "position": 0, "visible": true, "variation": true
}
```

A local attribute has `"is_taxonomy": false`, `"name": "Material"`, `"options": ["Cotton", "Linen"]`.

### 3.10 Variations (`variation.*` events)

Each variation is its own sync object (GVID, version). Its events and full snapshots carry these fields (deltas: changed ones only); all use `WC_Product_Variation` getters/setters with the same names and rules as the parent fields above unless noted.

| Field | Getter / setter | REST v3 (variations) | Payload key | Default | Notes |
|---|---|---|---|---|---|
| Attributes (combination) | `get_attributes()` / `set_attributes()` [V] | `attributes[] {id,name,option}` | `attributes[] {attribute_gtid|name, value_gtid|value}` | SL | Empty value = "Any …". Values are translated to the destination term **slug** (global) or the exact text (local). |
| Enabled | `get_status()` / `set_status()` | `status` | `status` | SO | `publish` = enabled, `private` = disabled [K]. |
| Description | `get_description()` / `set_description()` | `description` | `description` | SA | `wp_kses_post()`. |
| SKU | `get_sku()` / `set_sku()` | `sku` | `sku` | SL | Same uniqueness rules as products. An empty variation SKU inherits the parent's on display [K]; the stored value is synced, not the display value. |
| GTIN | `get_global_unique_id()` / `set_global_unique_id()` [V] | `global_unique_id` | `global_unique_id` | SL | |
| Regular / sale price, sale dates | as §3.4 | `regular_price`, `sale_price`, `date_on_sale_*_gmt` | same | SL / SA | Price rule (§6) applies. |
| Tax status, tax class | as §3.5 | `tax_status`, `tax_class` | same | SO | Tax class `parent` allowed [K]. |
| Manage stock, quantity, status, backorders, low stock amount | as §3.6 | `manage_stock` (bool or `"parent"`), `stock_quantity`, `stock_status`, `backorders`, `low_stock_amount` | same | §5 | If `manage_stock` is `parent`, the variation uses the parent's stock and **stock events target the parent GPID** (issue M-02). |
| Weight, dimensions, shipping class | as §3.7 | `weight`, `dimensions`, `shipping_class` | same | SA / SO | Empty = inherit from parent [K]. |
| Virtual, downloadable, downloads, download limit/expiry | as §3.11, §3.12 | `virtual`, `downloadable`, `downloads`, `download_limit`, `download_expiry` | same | SO / X | |
| Image | `get_image_id()` / `set_image_id()` | `image {id,src,name,alt}` | `image` (media object, §3.13) | SO | Applied in the media step. |
| Menu order | `get_menu_order()` / `set_menu_order()` | `menu_order` | `menu_order` | SO | Derived from the parent's `variation_gvids` order when absent. |
| Meta allow-list | `get_meta()` / `update_meta_data()` | `meta_data` | `meta_data` | X | §3.14. |

**Matching an existing destination variation (first link) [P]:** by GVID (`_svmp_gpid` on the variation); then by SKU **within the mapped parent**; then by exact attribute combination within the mapped parent. Two or more candidates → "Needs review" (spec §4).

### 3.11 Downloadable products

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Downloadable flag | `get_downloadable()` / `set_downloadable()` | `downloadable` | `downloadable` | SO | setter | bool | |
| Downloadable files | `get_downloads()` / `set_downloads( WC_Product_Download[] )` | `downloads[] {id,name,file}` | `downloads[] {id,name,file}` | **X** | Build `WC_Product_Download` objects; keep the **destination's existing download `id`** when the `file` URL is unchanged [P] | `wc_clean()` name; `esc_url_raw()` file; absolute HTTPS URL only | **Security caveat.** File URLs usually point into the source's protected `woocommerce_uploads` directory, which other sites cannot (and must not) read. WooCommerce's **Approved Download Directories** (since 6.5, on by default for new stores) rejects files outside approved locations [V], so the destination admin must approve the source's URL prefix or the download will be disabled. v1 never copies downloadable files between sites [P]: it syncs names and URLs only, opt-in per rule, and warns. Download IDs drive customer download permissions on each store; changing an `id` would revoke existing customers' access, hence the ID-preservation rule. |
| Download limit | `get_download_limit()` / `set_download_limit()` | `download_limit` | `download_limit` | SO | setter | int ≥ -1 (-1 unlimited) [K] | |
| Download expiry | `get_download_expiry()` / `set_download_expiry()` | `download_expiry` | `download_expiry` | SO | setter | int ≥ -1 (days) [K] | |

### 3.12 External products

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation | Notes |
|---|---|---|---|---|---|---|---|
| Product URL | `WC_Product_External::get_product_url()` / `set_product_url()` | `external_url` | `external_url` | SA | setter | `esc_url_raw()`, http/https | Affiliate links may differ per store. |
| Button text | `get_button_text()` / `set_button_text()` | `button_text` | `button_text` | SA | setter | `wc_clean()` | |

External products cannot manage stock or be shipped [K]; inventory fields are ignored for them.

### 3.13 Taxonomies and media

| Field | WC getter / setter | REST v3 | Payload key | Default | Apply method | Validation / sanitization | Notes |
|---|---|---|---|---|---|---|---|
| Categories | `get_category_ids()` / `set_category_ids()` | `categories[] {id,name,slug}` | `categories[] {gtid, slug, name, parent_gtid}` (parents before children) | SA | Resolve each `gtid` via `svmp_term_map`; missing → link by slug under the mapped parent, else create with `wp_insert_term( $name, 'product_cat', [ 'slug', 'parent' ] )` (§7.3); setter | `sanitize_title()` slug, `wc_clean()` name | Creation disabled → `SVMP-E3204`. When categories are **excluded** for the destination the key is absent and the copy's categories are untouched (no default-category assignment). If an included resolved list is empty, WooCommerce assigns the store's default category [K]. Term fields (name, description, parent) are synced by `term.updated` events (spec §5.1). Category thumbnail and display type: not synced in v1 [P]. |
| Tags | `get_tag_ids()` / `set_tag_ids()` | `tags[] {id,name,slug}` | `tags[] {gtid, slug, name}` | SA | Same as categories (flat) | same | |
| Brands | No CRUD prop [K]; `wp_get_object_terms( $id, 'product_brand' )` / `wp_set_object_terms()` after `save()` | `brands` [K: present when Brands is enabled; verify] | `brands[] {gtid, slug, name, parent_gtid}` | SA | Resolve like categories; `wp_set_object_terms( $id, $term_ids, 'product_brand' )` after save | same | Brands became a core WooCommerce feature with taxonomy `product_brand` in 9.6 [V]; stores can still disable it [V: community reports of `wc_feature_woocommerce_brands_enabled`]. If the taxonomy is not registered on the destination, brands are skipped with warning `taxonomy_missing` [P]. Third-party brand plugins use other taxonomies and are not mapped. |
| Featured image | `get_image_id()` / `set_image_id()` | `images[0]` | `image` | SO | Media step (spec §6.5), then setter | see media object | |
| Gallery | `get_gallery_image_ids()` / `set_gallery_image_ids()` | `images[1..n]` | `gallery[]` (ordered media objects) | SO | Media step, then setter | ≤ 50 items [P] | A partial failure keeps the successful images and marks the delivery `partial` (spec §6.5). |

**Media object [P]:**

```json
{
  "gmid": "gm_01JA…",
  "sha256": "9f2c…",
  "src": "https://source.example/wp-content/uploads/2026/10/shirt.jpg",
  "filename": "shirt.jpg",
  "mime": "image/jpeg",
  "bytes": 482113,
  "alt": "Blue linen shirt, front",
  "title": "Linen shirt",
  "caption": "",
  "description": ""
}
```

Apply: find an attachment with `_svmp_gpid = gmid` or `_svmp_sha256 = sha256` (de-duplication, spec §6.5); otherwise download (`wp_safe_remote_get`, 30 s, no redirects, DNS-pinned, host in `source_media_hosts`), validate (`wp_check_filetype_and_ext()`, allow-list jpg/jpeg/png/gif/webp/avif, ≤ 10 MB) and sideload (`media_handle_sideload()`), set `_svmp_gpid`, `_svmp_sha256`. Then set: alt → post meta `_wp_attachment_image_alt` (`wc_clean()`), title → `post_title`, caption → `post_excerpt`, description → `post_content` (`wp_kses_post()`) [K]. Alt/title/caption are **SA** at attachment level: an attachment shared by several products is updated only by its own `media.updated` events, not by each product snapshot [P]. Errors: E4101–E4105 (spec §11).

### 3.14 Custom meta (`meta_data`) allow-list

| Item | Rule |
|---|---|
| Default | **X** (off). An admin adds meta keys to the allow-list on the Rules screen. |
| Getter / setter | `get_meta( $key, true )` / `update_meta_data()`, `delete_meta_data()` |
| REST v3 | `meta_data[] {id,key,value}` |
| Payload | `meta_data: { "<key>": <JSON value> }` |
| Never allowed (hard deny-list) | `_svmp_*`; every key WooCommerce manages through props (`_price`, `_regular_price`, `_sale_price`, `_sku`, `_stock`, `_stock_status`, `_manage_stock`, `_product_attributes`, `_global_unique_id`, `_thumbnail_id`, `_product_image_gallery`, `_downloadable_files`, …); WordPress internals (`_edit_lock`, `_edit_last`, `_wp_old_slug`, `_wp_page_template`); stats (`total_sales`, `_wc_average_rating`, `_wc_rating_count`, `_wc_review_count`); keys matching `/(secret\|token\|password\|api[_-]?key\|license)/i` [P]. `WC_Data` refuses internal meta keys through `update_meta_data()` anyway [K]. |
| Values | JSON scalars, arrays and objects only. Strings for which `is_serialized()` is true are rejected (`SVMP-E3101`) to avoid storing PHP-serialized payloads that a destination plugin might unserialize [P]. Max 64 KB per key [P]. |
| Deletion | Only through an explicit `meta_deleted: ["<key>"]` marker in the delta for an included key [P]. A key absent from a payload is **never** deleted (absent ≠ empty, spec §16). |
| Caveat | Meta that holds local IDs (e.g. another plugin's references to posts) is meaningless on another site; the Rules screen warns when a value looks like an ID list [P]. |

---

## 4. Product type change

A snapshot whose `type` differs from the destination copy's type is a type change.

| From → To | Handling |
|---|---|
| Any supported → any supported | Load with the target class: `$class = WC_Product_Factory::get_product_classname( $id, $new_type ); $product = new $class( $id );` [V: factory method resolves and filters the class name; falls back to `WC_Product_Simple`] then apply the snapshot and `save()`. The data store writes the new `product_type` term on save and fires `woocommerce_product_type_changed` [K]. |
| `variable` → non-variable | WooCommerce's own handler for `woocommerce_product_type_changed` deletes the old variations [K: verify `WC_Post_Data::product_type_changed`]. We additionally delete our `svmp_map` variation rows via the ack (`variation_gvids` empty). |
| non-variable → `variable` | Parent saved first (no price), then `variation.created` events create the variations; `WC_Product_Variable::sync()` runs after each batch (§9.3). |
| `grouped` → other | `grouped_gpids` ignored; WooCommerce clears `_children` [K]. |
| → unsupported type | The source's next event is excluded with E3103 (§2). The existing copies stay as they were and are marked "Excluded" with a notice to the admin [P]. |
| Destination type differs because of a **local** edit | `type` is SL: the source type is reapplied and a warning is logged. |

---

## 5. Stock semantics by inventory model

The inventory model is a per-destination rule (network default, overridable per destination and relationship; spec §16, §5.3 rule 3).

| Aspect | Shared stock (default) | Source-authoritative | Independent |
|---|---|---|---|
| Events | `stock.adjusted` (order-driven, signed delta) and `stock.set` (manual/admin) | `stock.set` only | none |
| `stock_quantity` in product/variation events | **baseline only**: applied on create and initial link, with `_svmp_stock_seq` = the Hub's current `stock_seq` for the target; ignored afterwards (spec §5.3 rule 3) | applied on create/link; updates via `stock.set` from the source | never sent (omitted) |
| Ordering | Hub assigns a monotonic `stock_seq` per stock target; deltas applied in seq order; a `stock.set` with `base_stock_seq = n` is rebased: `set + Σ applied deltas with seq > n` (spec §5.3 rule 3) | `stock.set` in seq order | — |
| Exactly once | stock update + inbox insert in one DB transaction; delta older than inbox retention → **E3401**, stock reconcile, replay disabled | same | — |
| `stock_status` | derived by WooCommerce when managed [V]; synced as a field only when `manage_stock = false` | same | not synced (D) |
| `manage_stock`, `backorders`, `low_stock_amount` | field ownership (§3.6) | same | D by default |
| Delta apply | `wc_update_product_stock( $product, abs( $delta ), $delta < 0 ? 'decrease' : 'increase' )` [V: signature `( $product, $stock_quantity = null, $operation = 'set', $updating = false )`] inside `ApplyContext`, exactly once per `event_id` (inbox) | — | — |
| Set apply | `wc_update_product_stock( $product, $qty, 'set' )` [V], subject to the conflict policy (spec §8) | same, no conflict check (copies overwritten) | — |
| Destination does not manage stock | Delta skipped with warning `stock_not_managed` (the low-level data store method updates the quantity even when stock is not managed [V], so we must check first) | same | — |
| Variation with `manage_stock = parent` | Event `stock.target` is the parent's GPID (spec §5.2; M-02 resolved) | same | — |
| Fallback stock changes (POS, ERP, admin order edit) | `*_set_stock` fallback emits a delta = new value − `_svmp_stock_baseline`; ignored while the product is "in order context" | `stock.set` | — |
| Reconciliation | Nightly digest compares `stock`, `stock_seq`; mismatch → stock reconcile (`stock.set` with the latest `stock_seq`, spec §7) | mismatch → `reconcile` delivery with `stock.set` | — |

Notes:
- `wc_update_product_stock()` writes the quantity with a direct query to avoid race conditions, then re-reads it and updates the derived stock status [V/K]. It is the only write path for stock deltas.
- Low/no-stock notification emails are triggered on each store where stock changes [K: verify which code path triggers `woocommerce_low_stock` / `woocommerce_no_stock` outside order context]. Under shared stock this means every store's admin may get the same email. v1 default: suppress these notifications on copies while inside `ApplyContext` [P], configurable.
- Negative stock is possible with backorders; `intval()` not `absint()`.

---

## 6. Currency, price rules and units

### 6.1 Currency

- **No automatic FX conversion** in v1. The plugin never fetches exchange rates.
- Each site reports its store currency (`get_woocommerce_currency()` [K]) in the heartbeat (`svmp_sites.currency`).
- If source and destination currencies **differ** and no price rule exists for that lane (the **currency guard**, spec §16), the Hub omits `regular_price`, `sale_price` and sale dates from the payload for that destination (exclusion semantics: the destination's prices are untouched) and attaches warning `currency_mismatch`. On create, the copy is created with empty prices and status forced to `draft` [P].
- Multi-currency plugins that store per-currency prices in their own meta are out of scope unless those keys are allow-listed (§3.14).

### 6.2 Static price rules [P]

A field rule may define, per destination: `multiplier` (decimal), `add` (decimal), `rounding` (`none`, `0.01`, `.99`, `.00`, `.95`), applied to regular and sale prices before `set_*_price()`. It is a fixed admin-entered formula (as shown on the Rules mockup, "×1.00 EUR, rounding to .00"), not an exchange rate. The sale price is clamped below the regular price after rounding; if impossible, the sale price is dropped with a warning.

### 6.3 Weight and dimension units

If `weight_unit` / `dimension_unit` differ between sites, values are converted with `wc_get_weight( $value, $to_unit, $from_unit )` and `wc_get_dimension( $value, $to_unit, $from_unit )` [K] and rounded to 4 decimals. This is a deterministic unit conversion, not FX.

---

## 7. Tax class, shipping class and term mapping rules

### 7.1 Tax classes
Mapped by **slug**. `''` = Standard. The slug must exist on the destination (`WC_Tax::get_tax_class_slugs()` [K]). Missing → `SVMP-E3104`. Never auto-created. Optional per-lane slug alias map on the Rules screen (e.g. `reduced-rate` → `reduced`) [P].

### 7.2 Shipping classes
Mapped by **slug** in taxonomy `product_shipping_class`. Missing → `SVMP-E3105`. Never auto-created. Optional alias map as for tax classes [P].

### 7.3 Categories, tags, brands, attribute terms
1. Resolve by `gtid` in `svmp_term_map` for the destination.
2. Else link an existing destination term **by slug** in the same taxonomy (and, for hierarchical taxonomies, under the mapped parent) and record the link in `svmp_term_map` [P].
3. Else create (default on; per taxonomy switch "Create missing terms"). Parents are created first (`parent_gtid`). If `wp_insert_term()` returns `term_exists`, the existing term ID in the error data is linked instead [K].
4. Creation off or failed → `SVMP-E3204` (`SVMP-E3201` for a missing attribute taxonomy).
5. Term name/description/parent changes arrive as `term.updated` (spec §5.1); slugs are kept on the destination after creation (same policy as product slugs) [P].
6. Hooks: `created_term` / `edited_term` for `product_cat`, `product_tag`, `pa_*` (spec §5.4) **and `product_brand`** (data-model issue I-11).

---

## 8. Deletion semantics

The deletion policy is a Hub rule. Values [P]: `mirror_trash` (default, D-23 revised), `draft`, `trash`, `delete`, `ask` (delivery `awaiting_approval`, spec §6.1), `keep` (called `ignore` in earlier drafts).

Implemented behaviour [P]:

| Policy | Source trashes | Source restores | Source deletes permanently |
|---|---|---|---|
| `mirror_trash` | copy trashed | copy untrashed (status from `restore_status`, else WooCommerce's restore) | copy trashed; permanently deleted 30 days later (`_svmp_delete_after`, Action Scheduler `svmp_purge_copy`); a restore within the 30 days cancels it |
| `draft` | copy set to Draft; the previous status is kept in `_svmp_status_before` | previous status restored | copy set to Draft |
| `trash` | copy trashed | copy untrashed | copy trashed (never deleted) |
| `delete` | copy trashed | copy untrashed | copy and its variations deleted; the Hub removes that store's `svmp_map` rows |
| `ask` | waits for approval, then as `delete` | as `delete` | waits for approval, then as `delete` |
| `keep` | nothing | nothing | nothing |

A deleted variation is always deleted on the copy, whatever the policy.

| Source action | Event | Copy behaviour by policy |
|---|---|---|
| Move to Trash | `product.trashed` | `draft`: `set_status( 'draft' )` + save · `trash`: `$product->delete( false )` (`wp_trash_post`) · `delete`: same as trash (we never force-delete on a trash) [P] · `ask`: awaiting approval · `ignore`: nothing |
| Restore from Trash | `product.restored` | If the copy was trashed by us: `wp_untrash_post()`. Since WordPress 5.6 untrashed posts return as `draft` unless filtered [K], so the Hub includes the source's current `status` from canonical state in the `product.restored` apply (only if `status` is included for that destination). If the copy was drafted by policy, the same restore apply restores it (unless status is excluded or kept locally under `allow_and_keep`). |
| Delete permanently | `product.deleted` | `draft`/`trash`: as above · `delete`: `$product->delete( true )` — for a variable product this also deletes its variations [K] · `ask` / `ignore` as above. After a force delete the Hub removes the `svmp_map` rows for that site. |
| Variation deleted | `variation.deleted` | `$variation->delete( true )` (variations have no trash in the admin UI [K]); then `WC_Product_Variable::sync( $parent_id )`. Not subject to the product deletion policy, but subject to exclusion rules [P]. |
| Copy deleted locally | (copy emits nothing) | The Hub learns it at the next apply, when `target_local_id` no longer exists. v1: the delivery fails with `SVMP-E3002` and the admin chooses "Recreate" or "Unlink" [P]. |

Attachments are **never** deleted by sync (they may be used elsewhere). Terms are never deleted by product events.

---

## 9. Apply algorithm (Node) — pseudocode

This is design pseudocode, not plugin source.

### 9.1 Common envelope handling

```text
apply(request):                                              # one item of /node/apply or /node/apply-batch
  verify signature, timestamp, nonce                         # spec §9
  claim = inbox.claim(event_id, phase)                        # phase = fields | media
  if claim == FINAL: return inbox.stored_result(event_id, phase)
  if claim == IN_PROGRESS: return 503 + Retry-After, SVMP-E1006   # spec §6.5
  ApplyContext::run(function() {
      product = locate(request.target_local_id, envelope.gpid)     # Hub hint, verify _svmp_gpid; fallback svmp_local_map
      if product and incoming.version <= product.meta(_svmp_version):
          return result(skipped_stale)
      if product and product.meta(_svmp_exclude) excludes this site:
          return result(skipped_excluded)
      if phase == media: return media_step(product, payload)  # applied | partial | failed (E41xx); fields untouched
      payload = validate_and_sanitize(request.payload)        # §1.3; E3101/E3102; only keys present
      fields  = keys(payload)                                 # excluded fields were never added by the Hub
                minus _svmp_modified_fields   if local_edit_policy == allow_and_keep
                minus unchanged (hash equals _svmp_hash entry)    # no-op suppression
      if fields empty: return result(applied, no_op)          # no save(), no hooks
      refs    = request.refs                                  # Hub-resolved gp_/gv_ → local IDs on this site
      dispatch by type → apply_simple / apply_variable / apply_variation / apply_grouped / apply_external / adapter
                                                              # each calls a setter ONLY for keys in fields
      product.update_meta_data(_svmp_version, incoming.version)
      product.update_meta_data(_svmp_hash, merge(old hashes, hashes of applied fields))
      product.save()
      wc_delete_product_transients(product.id)                # §11.3; once per product per batch
      return result(applied, local_id, applied_version, media_pending, warnings)
  })
  inbox.store_result(event_id, phase, result)

apply_batch(items):                                          # spec §17.3, §18.5
  wp_defer_term_counting(true)                               # [V] designed for imports
  for item in items:
      if elapsed > 20 s or memory > 75% memory_limit: return processed + incomplete: true   # E1008 for the rest
      apply(item); wp_cache_flush_runtime()                  # [K] where available
  wp_defer_term_counting(false)                              # one recount
  WC_Product_Variable::sync(parent) once per touched parent
  add header X-Svmp-Load: q=…; t=…; m=…
```

`ApplyContext` also suppresses copy-side low-stock emails (§5) and the plugin's own change listeners (spec §5.3 rule 4a).

### 9.2 Simple and external

```text
apply_simple(product, f):
  if product is null:
      product = new WC_Product_Simple()                       # or WC_Product_External
      product.set_slug(sanitize_title(f.slug))                # set-on-create
      if inventory_model != independent and has(f.stock_quantity):
          product.set_stock_quantity(f.stock_quantity)        # create / initial link only: baseline
          product.update_meta_data(_svmp_stock_seq, request.stock_baseline_seq)
      product.add_meta_data(_svmp_gpid, gpid); _svmp_role = copy; _svmp_source_site; _svmp_source_id
  else if product.get_type() != f.type:
      product = convert_type(product, f.type)                 # §4
  check_sku(product.id, f.sku)                                # wc_product_has_unique_sku → E3001/E3002
  check_gtin(product.id, f.global_unique_id)
  f.tax_class      = map_tax_class(f.tax_class)               # E3104
  f.shipping_class_id = map_shipping_class(f.shipping_class)  # E3105
  f.category_ids   = map_terms('product_cat', f.categories)   # E3204
  f.tag_ids        = map_terms('product_tag', f.tags)
  f.upsell_ids     = resolve(refs, f.upsell_gpids)            # drop unresolved + warn
  f.cross_sell_ids = resolve(refs, f.cross_sell_gpids)
  apply_price_rule(f)                                         # §6
  convert_units(f)                                            # §6.3
  drop stock_quantity unless creating or initial link; drop stock_status if f.manage_stock
  errors = product.set_props(props_from(f))                   # props_from(f) contains ONLY keys present in f; returns WP_Error on invalid props [K]
  if is_wp_error(errors): throw E3101(errors)
  apply_attributes(product, f.attributes)                     # local only for simple; global via term map
  apply_meta_allow_list(product, f.meta_data)
  product.save()                                              # need an ID before terms/media
  set_brands(product.id, f.brands)                            # wp_set_object_terms(..., 'product_brand')
```

### 9.3 Variable parent and variations

```text
apply_variable(product, f):
  as apply_simple but class WC_Product_Variable, and:
  - do not set regular/sale price, stock_status on the parent (derived)
  - parent-level stock only if f.manage_stock (parent-managed stock)
  - apply_attributes(product, f.attributes)                   # incl. variation flags (must precede variations)
  - product.set_default_attributes(map_default_attributes(f.default_attributes))
  product.save()
  # variations are deleted only by variation.deleted events (never by a missing list entry)
  WC_Product_Variable::sync(product.id)                       # price + stock status from children [V]; deferred to batch end in apply_batch
  wc_delete_product_transients(product.id)

apply_variation(variation, f):          # variation.* events
  parent_id = resolve(refs, f.parent_gpid) or throw E3301     # see data-model I-03
  parent = wc_get_product(parent_id); require parent.is_type('variable')
  if variation is null:
      variation = new WC_Product_Variation(); variation.set_parent_id(parent_id)
      variation.add_meta_data(_svmp_gpid, gvid) …
  variation.set_attributes(map_variation_attributes(parent, f.attributes))   # slug ⇒ term slug/value; E3201/E3204
  check_sku / check_gtin
  variation.set_props(props_from(f))     # price (rule), tax, stock flags, dims, shipping class, downloads (if X enabled)
  variation.save()
  media_step(variation, f.image)
  WC_Product_Variable::sync(parent_id)   # once per request: deferred to end of apply when several variations arrive in one batch
  wc_delete_product_transients(parent_id)
```

WooCommerce itself defers a parent sync after a variation save to the end of the request [K: `wc_deferred_product_sync()`]; we call `WC_Product_Variable::sync()` explicitly so the parent's price and stock status are correct before the apply result is returned [V: `sync()` loads the variable data store, runs `sync_price()` and `sync_stock_status()`, then saves when `$save` is true].

### 9.4 Grouped

```text
apply_grouped(product, f):
  as apply_simple with class WC_Product_Grouped, no price/stock/shipping fields
  product.set_children(resolve(refs, f.grouped_gpids))        # unresolved → dropped + warning; re-dispatch later
  product.save()
```

### 9.5 Stock events

```text
apply_stock_adjusted(product, delta, seq):     # spec §5.3 rule 3
  if event older than inbox retention: return failed(E3401)
  if !product.get_manage_stock(): return applied + warning(stock_not_managed)
  if seq <= last set base on this target: return skipped_stale(before_set)
  BEGIN; inbox.insert(event_id); wc_update_product_stock(product, abs(delta), delta < 0 ? 'decrease' : 'increase'); COMMIT
apply_stock_set(product, qty, base_stock_seq, seq):
  target = qty + Σ(applied deltas on this target with seq > base_stock_seq, incl. own unacknowledged local deltas)
  BEGIN; inbox.insert(event_id); wc_update_product_stock(product, target, 'set'); _svmp_stock_seq = seq; COMMIT
  if product is variation: WC_Product_Variable::sync(parent_id)
```

---

## 10. Payload examples

### 10.1 Delta event from the source (`product.updated`, abridged)

```json
{
  "event_id": "evt_01JB…", "type": "product.updated", "schema": 1,
  "emitting_site": "site_01ab…", "source_id": 10233, "gpid": "gp_01JA…",
  "version": 7, "base_version": 6,
  "changed_fields": ["regular_price", "categories"],
  "snapshot": {
    "regular_price": "45.00",
    "categories": [ { "gtid": "gt_01JA…", "slug": "shirts", "name": "Shirts", "parent_gtid": "gt_01J9…" } ]
  },
  "field_hashes": { "name": "3b1f…", "regular_price": "a9c2…", "categories": "77d0…", "description": "e41a…" }
}
```

Only changed values travel; `field_hashes` covers every sync-eligible field of the source's current state (self-healing, spec §5.3 rule 1). The payload to a destination that excludes categories contains only `regular_price`.

### 10.2 Full eligible snapshot (create, initial sync, reconcile; simple product, abridged)

```json
{
  "type": "simple",
  "name": "Linen shirt",
  "slug": "linen-shirt",
  "status": "publish",
  "catalog_visibility": "visible",
  "featured": false,
  "description": "<p>Breathable linen…</p>",
  "short_description": "<p>Summer classic.</p>",
  "sku": "TS-LIN-001",
  "global_unique_id": "4006381333931",
  "regular_price": "49.00",
  "sale_price": "",
  "date_on_sale_from_gmt": null,
  "date_on_sale_to_gmt": null,
  "tax_status": "taxable",
  "tax_class": "",
  "manage_stock": true,
  "stock_quantity": 37,
  "stock_status": "instock",
  "backorders": "no",
  "low_stock_amount": 5,
  "sold_individually": false,
  "weight": "0.30",
  "dimensions": { "length": "30", "width": "25", "height": "3" },
  "shipping_class": "small-parcel",
  "virtual": false,
  "downloadable": false,
  "upsell_gpids": ["gp_01JA…"],
  "cross_sell_gpids": [],
  "purchase_note": "",
  "menu_order": 0,
  "reviews_allowed": true,
  "attributes": [ { "is_taxonomy": false, "name": "Material", "options": ["Linen"], "position": 0, "visible": true, "variation": false } ],
  "categories": [ { "gtid": "gt_01JA…", "slug": "shirts", "name": "Shirts", "parent_gtid": "gt_01J9…" } ],
  "tags": [],
  "brands": [ { "gtid": "gt_01JC…", "slug": "northwind", "name": "Northwind", "parent_gtid": null } ],
  "image": { "gmid": "gm_01JA…", "sha256": "9f2c…", "src": "https://…/shirt.jpg", "alt": "Blue linen shirt" },
  "gallery": [],
  "meta_data": {}
}
```

---

## 11. Known WooCommerce behaviours that affect sync

| # | Behaviour | Consequence for us |
|---|---|---|
| 11.1 | **Variable product prices** are derived from children by `WC_Product_Variable::sync()` → data store `sync_price()`; parent stock status by `sync_stock_status()` (in stock if any child is in stock, else on backorder if any child is, else out of stock) [V]. | Never sync parent prices; always call `sync()` after variation changes. |
| 11.2 | **Stock status auto-derivation**: when stock is managed, `validate_props()` sets `instock`/`onbackorder`/`outofstock` from quantity, backorders and the out-of-stock threshold (`woocommerce_notify_no_stock_amount`); when not managed it clears quantity, low-stock amount and resets backorders to `no` [V]. | Apply `stock_status` only for unmanaged stock; expect `backorders`/`low_stock_amount` to be reset when `manage_stock = false`. Do not count that reset as a local modification. |
| 11.3 | **Transients**: `wc_delete_product_transients( $id )` clears global on-sale/featured/stock-count transients and per-product ones (children, variation prices, related products) and fires `woocommerce_delete_product_transients` [V]. Newer versions moved some of this into a `ProductUtil` class [V]. | Call it after each apply (once per product per request); the REST controllers do the same [V]. |
| 11.4 | **Product meta lookup table** `wc_product_meta_lookup` (SKU, prices, stock, stock status, on-sale, tax status/class, ratings, sales; newer schemas also include the GTIN [V/K]) is maintained by the data store on CRUD saves [V/K]. | Never write product meta directly; CRUD keeps the lookup table right. Direct SQL (or `update_post_meta`) leaves it stale (spec §5.4). |
| 11.5 | **Attribute lookup table** (layered navigation) is updated by the data store on save, possibly via scheduled actions; it can be regenerated with `wc palt regenerate` / `regenerate_for_product <id>` and from Status → Tools [V]. | After bulk initial sync, recommend `wc palt regenerate` in the runbook; filters may lag a few seconds when updates are queued. |
| 11.6 | **Scheduled sales** are applied by a daily WooCommerce cron that updates `_price` [K]. | Sync the dates; never sync `_price`. Each destination's cron applies the change itself. |
| 11.7 | **Type change** fires `woocommerce_product_type_changed`; core deletes variations when leaving `variable` [K]. | See §4. |
| 11.8 | **New global attribute**: `wc_create_attribute()` stores the attribute, but its `pa_*` taxonomy is registered only on the next request [K]. | Call `register_taxonomy()` for the new `pa_*` in the same request before inserting terms. |
| 11.9 | **Unique values**: SKU (`wc_product_has_unique_sku()`, filterable) [V] and GTIN (setter rejects duplicates/invalid values) [V]. Slugs are made unique by WordPress [K]. | Pre-check to return clear E3001/E3101 errors instead of exceptions. |
| 11.10 | **`set_props()`** collects setter exceptions into a `WP_Error` instead of throwing [K]; individual setters throw `WC_Data_Exception` [K]. | Always check the `set_props()` return; map to E3101. |
| 11.11 | **Approved Download Directories** block files outside approved locations [V]. | Downloads are opt-in (X) with warnings (§3.11). |
| 11.12 | **Content filtering**: WordPress applies kses to post content on save when the current user lacks `unfiltered_html` [K]. The apply request runs without a privileged user. | Scripts, iframes and some embeds in descriptions are stripped on copies. Documented; consistent with spec §9 (`wp_kses_post`). |
| 11.13 | **Untrash status**: since WordPress 5.6, restored posts become `draft` unless filtered (`wp_untrash_post_status`) [K]. | §8 restore handling. |
| 11.14 | **Duplicate product** copies meta [K]. | Strip `_svmp_*` on `woocommerce_product_duplicate` (data-model §8). |
| 11.15 | **Product factory** returns `WC_Product_Simple` for unknown/missing classes [V]. | An unsupported extension type whose plugin is inactive would load as "simple"; detect via the `product_type` term, not the loaded class, before exporting (§2). |
| 11.16 | **Low-level stock write** (`WC_Product_Data_Store_CPT::update_product_stock()`) ignores the manage-stock setting and updates the DB directly [V]. | Check `manage_stock` before applying deltas (§5). |
| 11.17 | **Brands** is a core feature since 9.6 (`product_brand`) but can be disabled, and a `/brand/` permalink base can clash with existing setups [V]. | Skip with warning if the taxonomy is missing (§3.13). |

---

## 12. Issues found in canonical spec

> **Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](../architecture/spec-review-resolutions.md).** Kept as the record of the v1.0 review (prefix DM-M- in the resolutions document). The Status column names the governing canonical section.

| ID | Spec section | Issue | Proposed fix | Status |
|---|---|---|---|---|
| M-01 | §5.3 rules 1 and 3 | Rule 1 says every snapshot carries the full current value of every sync-eligible field, which includes `stock_quantity`. Under **shared stock**, applying that value on `product.updated` would overwrite deltas applied concurrently on the destination (e.g. a sale on the copy between the source's save and the delivery), reintroducing overselling. | State explicitly: under shared stock, `stock_quantity` (and `stock_status` when managed) in product/variation snapshots is **informational** after creation; quantity changes on existing copies only arrive through `stock.adjusted` / `stock.set`. Applied on create only. | Resolved: stock only on create/link (§5.3 rule 3); payloads are now deltas (§5.3 rule 1) |
| M-02 | §5.1, §5.3 rule 3 | Stock events do not say which object they target. For a variation with `manage_stock = parent`, stock lives on the parent; an order for the variation reduces the parent's stock. | Stock events carry the GPID/GVID of the object that **manages** the stock (parent GPID in that case). The destination checks that its copy manages stock at the same level; if not → warning `stock_level_mismatch` and no apply. | Resolved: `stock.target` names the stock-managing entity (§5.2) |
| M-03 | §11, §6.2 | E3103 "unsupported product type" is listed as a permanent error, but for unsupported types the intended outcome is a quiet exclusion, not a dead-letter on every save. | Hub creates such deliveries directly as `excluded` with `last_error_code = SVMP-E3103` (destinations advertise supported types in the heartbeat). `needs_admin` only when a destination unexpectedly cannot apply a type. | Resolved: excluded up front; E3103 only after a type change (§5.3 rule 6) |
| M-04 | §9, D-08 | The apply request's WordPress user is undefined. It affects kses filtering (§11.12), revision authorship, and any third-party code checking `current_user_can()` during `save()`. | Decide (D-08): run apply as user 0 (no capabilities; descriptions filtered) or as a dedicated low-privilege "Product Sync" user with `edit_products` and, optionally, `unfiltered_html`. Recommendation: dedicated user without `unfiltered_html`. | Resolved: no user switch, `wp_kses_post` always (§6.6); the dedicated-user option was not adopted |
| M-05 | §4 (initial linking) | "Match by SKU inside the same product type" does not cover variations, whose SKUs can collide across different parents. | Variations are linked only within an already-linked parent: GVID → SKU within parent → attribute combination (§3.10). | Resolved: variations matched within the linked parent (§4) |
| M-06 | §5.4 | `product_brand` missing from term hooks (also data-model I-11). | Add it. | Resolved: `product_brand` in term hooks (§5.4) |
| M-07 | §6.4 / §6.6 | References to other products (upsells, cross-sells, grouped children) and the variation parent need destination-local IDs, but the apply contract has no field for Hub-resolved references. | Hub adds `refs: { "<gp_/gv_ id>": <local_id> }` and `target_local_id` to every apply request (data-model I-06). | Resolved: `target_local_id` and `refs` on every apply (§4) |

## 13. Sources

- REST API v3 products (`global_unique_id`, `date_on_sale_from` / `_gmt`): <https://developer.woocommerce.com/docs/apis/rest-api/v3/products/>, <https://developer.woocommerce.com/docs/apis/rest-api/v3/>
- `set_global_unique_id()` (validation, WC 9.1.0): <https://wp-kama.com/plugin/woocommerce/function/WC_Product::set_global_unique_id>; `wc_product_pre_has_global_unique_id`: <https://wp-kama.com/plugin/woocommerce/hook/wc_product_pre_has_global_unique_id>; storage as `_global_unique_id`: <https://hollerwp.com/woocommerce-gtin-upc-ean-field/>
- `wc_product_has_unique_sku()` and filters: <https://wp-kama.com/plugin/woocommerce/function/wc_product_has_unique_sku>, <https://hooks.wbcomdesigns.com/reference/functions/wc_product_has_unique_sku/>, <https://wp-kama.com/plugin/woocommerce/hook/wc_product_pre_has_unique_sku>
- Brands in core (9.6): <https://developer.woocommerce.com/2025/01/17/enabling-brands-update-for-woocommerce-9-6>, <https://woocommerce.com/document/managing-product-taxonomies/product-brands/>, <https://wp-kama.com/plugin/woocommerce/function/WC_REST_Product_Brands_Controller>, <https://superspeedyplugins.com/2025/02/07/woocommerce-9-6-1-update-breaks-brand-urls>
- `WC_Product_Variable::sync()` and stock-status sync: <https://hooks.wbcomdesigns.com/reference/classes/wc_product_variable/sync/>, <https://wp-kama.com/plugin/woocommerce/function/WC_Product_Variable::sync>, <https://wp-kama.com/plugin/woocommerce/function/WC_Product_Variable_Data_Store_CPT::sync_stock_status>
- `wc_update_product_stock()` and data store stock update: <https://docs.woocommerce.com/WC-apidocs/files/woocommerce-includes-wc-stock-functions.html>, <https://hooks.wbcomdesigns.com/reference/functions/wc_update_product_stock/>, <https://wp-kama.com/plugin/woocommerce/function/WC_Product_Data_Store_CPT::update_product_stock>
- `validate_props()` stock logic: <https://hooks.wbcomdesigns.com/reference/classes/wc_product/validate_props/>, <https://wp-kama.com/plugin/woocommerce/function/WC_Product::validate_props>, <https://hooks.wbcomdesigns.com/reference/classes/wc_product_variable/validate_props/>
- Attribute storage: <https://hooks.wbcomdesigns.com/reference/classes/wc_product_data_store_cpt/read_attributes/>, <https://hooks.wbcomdesigns.com/reference/classes/wc_product/set_attributes/>, <https://docs.WooCommerce.com/wc-apidocs/files/woocommerce-includes-admin-meta-boxes-class-wc-meta-box-product-data.html>
- Lookup tables: <https://hooks.wbcomdesigns.com/reference/functions/wc_update_product_lookup_tables/>, <https://wp-kama.com/plugin/woocommerce/function/WC_Product_Data_Store_CPT::get_data_for_lookup_table>, <https://developer.woocommerce.com/docs/wc-cli/wc-cli-commands/wc-palt/>, <https://webkul.com/blog/woocommerce-product-attributes-lookup-table/>
- `wc_delete_product_transients()`: <https://hooks.wbcomdesigns.com/reference/functions/wc_delete_product_transients/>, <https://wp-kama.com/plugin/woocommerce/function/wc_delete_product_transients>
- Product factory: <https://hooks.wbcomdesigns.com/reference/classes/wc_product_factory/get_product_classname/>, <https://wp-kama.com/plugin/woocommerce/function/wc_get_product_object>
- Approved Download Directories: <https://woocommerce.com/document/approved-download-directories>, <https://developer.woocommerce.com/2022/04/14/approved-download-directories/>, <https://developer.woocommerce.com/2025/03/11/keep-your-server-safe-with-approved-download-directories/>

Code-reference mirrors (wp-kama, wbcomdesigns) reproduce WooCommerce source; claims taken from them are marked [V] but must still be checked against the WooCommerce repository for the release under test.
