# Compatibility Matrix

- **Version:** 0.2 (draft, aligned with canonical spec v1.2)
- **Date:** 2026-10-16
- **Status:** Proposed. Depends on decisions D-10 (supported version range) and D-09 (reference environment R1, performance targets) and the canonical spec.
- **Binding source:** `docs/architecture/canonical-spec.md` v1.2. Where this document and the canonical spec disagree, the canonical spec wins. The disagreements listed in [section 10](#10-issues-found-in-canonical-spec) are resolved in spec v1.1/v1.2.

**Read this first.**

- Nothing has been tested yet. No code exists. Every compatibility statement below is an **expectation**, not a result. Wherever this document says "Not yet tested", that is the real state.
- We do **not** claim universal compatibility with any plugin, theme or host. WordPress sites differ too much. A row says "expected to work" only when the behaviour follows from how the plugin is designed and how the other component is documented to behave.
- Labels follow the canonical spec: **[V]** verified against an official or credible source (via search extracts, because direct access to wordpress.org and woocommerce.com is blocked here; URLs in [Sources](#sources)), **[K]** working knowledge that must be re-verified, **[P]** our proposal.

## 1. Platform requirements

The "Tested target" column is what the release must be tested against before shipping (see [section 8](#8-test-matrix-to-run-before-release)). It is not a claim that testing has happened.

| Component | Minimum | Recommended | Tested target at v1 release | Label | Notes |
|---|---|---|---|---|---|
| PHP | 8.1 | 8.3 or newer | 8.1, 8.3, 8.4 | [P] min; [V] context | WooCommerce 11.6 (planned Feb 2027) requires PHP 8.1 [V, S1]. WooCommerce 11.3 shows an admin notice on PHP 7.4/8.0 and those stores can update up to 11.5 [V, S1]. WooCommerce recommends PHP 8.3+ for new hosting [V, S1]. Our 8.1 floor is stricter than WooCommerce 10.5–11.5 (which still allow 7.4), so some WooCommerce stores will be unable to install our plugin until they upgrade PHP. |
| PHP extensions | `sodium` (libsodium), `json`, `curl` or `openssl` streams, `mbstring` | `intl`, `imagick` or `gd` for media | — | [K] | `sodium` is bundled with PHP ≥ 7.2 but can be disabled by hosts; WordPress ships a `sodium_compat` polyfill [K]. Site Health must report which is in use. |
| WordPress | 6.9 | Latest 7.0.x | 6.9.x (latest point), 7.0.x (latest point) | [P] min; [V] context | WordPress 7.0 is released and requires PHP 7.4+ [V, S5]. Exact 7.0 release date differs between sources (May 20 vs June 13, 2026) and the current 7.0.x point version is not confirmed [K: re-verify]. |
| WooCommerce | 10.8 (canonical §3) | Latest 11.x | 10.8, 11.0, latest 11.x at release | [P] min; [V] context | WooCommerce 11.2.1 is the current WordPress.org listing and requires WordPress 7.0 [V, S2]. WooCommerce 11.0 required WordPress 6.9 [V, S2]. Official table: WC 10.5 → WP 6.7, WC 10.6/10.7 → WP 6.8, WC 10.8 → WP 6.9, all PHP 7.4 [V, S3]. A node on WordPress 6.9 can therefore run WooCommerce up to 11.1 only. |
| Action Scheduler | Version bundled with the installed WooCommerce | — | 3.9.x (bundled in WC 10.x) and 4.x (bundled from WC 11.0) | [V] | Action Scheduler 4.0.0 ships with WooCommerce 11.0. It purges **failed** actions after 3 months by default, runs cleanup as a daily task at 3 am site time, and cancels actions with corrupted data [V, S6, S7]. 4.1.0 and 4.2.0 followed [V, S6]. We must not rely on Action Scheduler history as a durable record; our own tables are the record (canonical spec §10). |
| MySQL / MariaDB | MySQL 8.0 / MariaDB 10.6 | MySQL 8.0+ / MariaDB 10.11+ | MySQL 8.0, MariaDB 10.6, 10.11 | [P] | InnoDB, utf8mb4 (canonical spec §3). Hub intake uses a DB transaction (§6), so MyISAM tables are not supported. |
| HTTPS | Required on Hub and every Node | Valid public certificate | — | [P] | Canonical spec §6 step 6 and §9. `localhost` development is the only exception, behind a flag. |
| Server-side runner | **Required on the Hub**: `wp svmp worker` in cron loop mode (`--max-runtime=55` every minute with `flock`) or daemon mode (systemd); recommended on Nodes | Runner on all sites | Cron loop, daemon and "no runner" on Nodes | [P] (canonical §18.1) | A plain per-minute `wp action-scheduler run` cannot meet PT-01. See [section 5.1](#51-hosting-profiles-and-performance-presets). |
| WP-CLI | **Required on the Hub** (the runner is a WP-CLI command); optional on Nodes | 2.10+ [K] | Latest | [K] | Needed for `wp svmp worker` and `wp svmp …` commands. |
| Memory (`WP_MEMORY_LIMIT` / PHP `memory_limit`) | 256 MB | 512 MB on the Hub | — | [P] | WooCommerce itself recommends at least 256 MB [K: re-verify]. Large variable products (100+ variations) with full snapshots need more. |
| `max_execution_time` | 30 s | 60–120 s (CLI: unlimited) | — | [P] | Action Scheduler's default batch time limit is 30 s [K]. Media sideloads use a 30 s download timeout (canonical spec §6). |
| `upload_max_filesize` / `post_max_size` | Not used for sync payloads (JSON bodies) | ≥ 16 MB if admins upload large images | — | [K] | Event batches are JSON; a 20-event batch of large variable products can exceed 2–8 MB. See `post_max_size` in [section 5](#5-hosting-limitations). |

### 1.1 Version support policy [P]

- **WordPress:** WooCommerce follows an **L-1** policy: the latest WordPress version and the previous one, since WooCommerce 7.8 (June 2023) [V, S4]. The canonical spec now says L-1 (CS-01 resolved). We propose: our minimum WordPress version is the **lower** of (a) the previous major WordPress branch, and (b) the minimum required by the oldest WooCommerce version we support. Today that is 6.9.
- **WooCommerce:** support the latest WooCommerce minor at release and a few minors back (10.8 in canonical §3 at the time of writing), re-evaluated each release. Raising the minimum is a minor-version change of our plugin and is announced one release ahead.
- **PHP:** 8.1 minimum, matching WooCommerce 11.6.
- **Headers:** `Requires at least`, `Requires PHP`, `Requires Plugins: woocommerce`, `WC requires at least`, `WC tested up to` must state these values (see `docs/operations/deployment-and-upgrades.md`).

## 2. WooCommerce feature compatibility

| Feature | Expected behaviour | Declaration / mechanism | Label | Test status |
|---|---|---|---|---|
| **HPOS** (High-Performance Order Storage) | We never read or write order tables directly. Order context comes only from the stock hooks `woocommerce_reduce_order_item_stock` / `woocommerce_restore_order_item_stock` and the WC order API. Works the same with HPOS on, off, or in compatibility (sync) mode. | `FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true )` in `before_woocommerce_init` [V: canonical spec §3]. HPOS is the default for new stores since WC 8.2; existing stores opt in; compatibility mode syncs posts and order tables [V, S8]. | [V] feature, [K] hooks | Not yet tested |
| **Cart and Checkout blocks** | No front-end output. Orders placed through block checkout reduce stock through the same core functions as classic checkout [K]. | `cart_checkout_blocks` compatibility declaration (canonical spec §3). | [K] | Not yet tested |
| **Classic product editor** | Our native touch-points (meta box, "Sync" product data tab, per-variation status line) are built for the classic editor only (canonical spec §12). | `woocommerce_product_data_tabs`, `woocommerce_product_data_panels`, `woocommerce_product_after_variable_attributes` [K]. | [K] | Not yet tested |
| **Product editor beta (block-based)** | Removed from WooCommerce core in 11.0 (package, pages, feature toggle, routes) [V, S9]. On WC 10.8–10.9 a store may still have the beta enabled. There, sync still works because saves go through WC CRUD and fire the same product hooks [K], but our product-screen touch-points do not appear. Admins see a notice suggesting the classic editor. | Feature-flag check at runtime [P]. | [V] removal, [K] hooks | Not yet tested |
| **Product types: simple, variable** | Supported in v1. Variations are synced as children with their own GVID and version (canonical spec §4, §5.3). | WC CRUD (`WC_Product_Simple`, `WC_Product_Variable`, `WC_Product_Variation`). | [P] | Not yet tested |
| **Product types: grouped, external/affiliate** | Proposed for v1: grouped products sync their own fields; child links are resolved through GPIDs and are skipped with a warning if a child is not yet mapped. External products sync URL and button text. No stock. | WC CRUD. | [P] | Not yet tested |
| **Product types added by extensions** (bundle, composite, subscription, booking, gift card, …) | Not supported in v1. **Excluded up front** with reason `unsupported_type` (not a failure, canonical §5.3 rule 6). **SVMP-E3103** only when a linked product's type changes to an unsupported one. | Product type allow-list [P]. | [P] | Not yet tested |
| **Stock management levels** | Product-level and variation-level managed stock are both handled. A variation that inherits stock from its parent (`manage_stock = parent`) is synced on the parent's stock [K: confirm WC semantics]. Products with stock management **off** sync stock **status** only. | WC CRUD getters. | [K] | Not yet tested |
| **Backorders, low-stock threshold, "hold stock" minutes** | Backorder setting and low-stock threshold are product fields (eligible for sync per field mapping). Hold-stock is a store setting and is not synced; pending orders reserve stock locally only. | — | [K] | Not yet tested |
| **WooCommerce Brands (core)** | Brands are a core feature since WC 9.6, enabled by default for upgrading stores, taxonomy `product_brand` [V, S10]. Every supported WC version (≥ 10.8) has it. `product_brand` is in the canonical term hooks (§5.4; CS-02 resolved), so brands sync like categories; if a destination has Brands disabled, brands are skipped with warning `taxonomy_missing`. Third-party brand plugins with their own taxonomy (e.g. Perfect Brands, `pwb-brand`) are out of scope for v1. | — | [V] | Not yet tested |
| **GTIN / UPC / EAN / ISBN field** | Core field since WC 9.2, stored as `_global_unique_id`, uniqueness enforced per store [V-credible, S11; K for exact behaviour]. Expected to be synced as a normal field. If a destination already has a *different* product with the same GTIN, the save fails validation; this maps to **SVMP-E3101 invalid field** and goes to `needs_admin`. Variation-level GTIN behaviour: [K, verify]. | WC CRUD `set_global_unique_id()` [K]. | [K] | Not yet tested |
| **SKU uniqueness** | WooCommerce enforces unique SKUs per store [K]. A copy carries the source SKU. If a destination has an *unlinked* product with that SKU, the node returns **SVMP-E3001 SKU exists unlinked**; it never creates a duplicate and never auto-links outside initial linking (canonical spec §4). | — | [K] | Not yet tested |
| **Multisite** | Each sub-site can be a Node or the Hub, activated **per site**. Network activation is **not supported** in v1 (canonical spec §3). Each sub-site has its own tables (`{$wpdb->prefix}` includes the blog ID) [K], its own `site_id`, secret and fingerprint. Two sub-sites of one network may both be nodes. | Activation guard refuses network activation [P]. | [P] | Not yet tested |
| **WooCommerce REST API (wc/v3)** | Not used for sync. Products changed **by** other systems through wc/v3 go through CRUD, so our hooks detect them (actor `rest`) [K]. | — | [K] | Not yet tested |
| **WooCommerce Admin / `wc_admin_register_page`** | Our React admin page uses the WooCommerce admin header [V: canonical spec §1]. | — | [V] | Not yet tested |
| **Coming-soon / store-not-live mode** | Our REST routes must stay reachable when the store is in "coming soon" mode [K: confirm that WC's coming-soon mode does not block `/wp-json/`]. | — | [K] | Not yet tested |

## 3. Third-party extension assessment

Risk: **High** = likely to break sync or data without mitigation; **Medium** = works with configuration or has partial gaps; **Low** = expected to be unaffected. "v1 support status" is one of: *Expected to work*, *Partial*, *Not supported*, *Out of scope*. Every row is **Not yet tested**.

### 3.1 Caching

| Extension / component | Risk | Expected behaviour | v1 support status | Mitigation |
|---|---|---|---|---|
| Page cache plugins (WP Rocket, W3 Total Cache, WP Super Cache, LiteSpeed Cache) | Medium | Sync calls are POSTs (not cached) except the Hub's `GET` calls to Nodes (`/node/digest`, `/node/export`, `/node/product/{id}/snapshot`, `/node/health`). A page cache or CDN that caches REST GET responses would return stale data. | Expected to work with exclusions | Every signed `svmp/v1` response carries `Cache-Control: no-store, private` and a response signature (canonical §9.2). Document an exclusion for `/wp-json/svmp/` and `?rest_route=/svmp/`. Doctor test fetches the digest twice with different nonces and verifies the response signature (CS-05 resolved). |
| Host page caches (Varnish, Nginx FastCGI cache, LiteSpeed server cache) | Medium | As above; usually bypassed for logged-out POST requests [K]. | Expected to work with exclusions | Same exclusions at host level. |
| Cloudflare "Cache Everything" / APO | Medium | APO is designed to bypass WP REST [K]; custom Cache Everything rules can cache `/wp-json/`. | Expected to work with exclusions | Cache rule bypass for `/wp-json/svmp/*`. |
| Persistent object cache (Redis Object Cache, Memcached, LiteSpeed object cache) | Medium | Transients are stored in the object cache and can disappear before expiry (eviction, flush) [V-credible, S12]. The nonce replay store (canonical spec §9) uses object cache + DB fallback, so eviction must never make a replayed nonce look new. Rate-limit buckets may reset on flush (acceptable). WooCommerce product caches are invalidated by CRUD saves [K]. | Expected to work | Nonce check always falls back to the DB table on cache miss [P]. Never store durable state (outbox, inbox, deliveries, secrets) in transients. Doctor reports cache type and eviction policy if detectable. |
| Plugins that call `wp_cache_flush()` frequently | Low | Loses cached nonces / buckets only. | Expected to work | DB fallback. |

### 3.2 Security, firewalls and access control

| Extension / component | Risk | Expected behaviour | v1 support status | Mitigation |
|---|---|---|---|---|
| Wordfence (firewall, rate limiting, "disable REST for anonymous" options, login security) | High | Server-to-server REST calls carry no cookies and may be rate-limited or blocked as anonymous REST traffic. Security plugins can block suspicious outgoing requests [V-credible, S13]. Salt regeneration features change `AUTH_KEY`/`SECURE_AUTH_SALT`; if `SVMP_ENCRYPTION_KEY` is not set, stored secrets become undecryptable. | Partial (needs configuration) | Set `SVMP_ENCRYPTION_KEY` (strongly recommended, see installation guide). Allow-list the Hub's egress IP on each node and each node's IP on the Hub; allow `/wp-json/svmp/v1/*`. Troubleshooting maps blocks to SVMP-E2006 / E1001. |
| Sucuri WAF / Solid Security / All In One WP Security / "Disable REST API" plugins | High | May require authentication for all REST routes or block unknown user agents. Our routes authenticate by signature, not by WP user, so "logged-in only" REST restrictions break them. | Partial | Allow-list the `svmp/v1` namespace in the plugin's REST settings. Use a stable, descriptive user agent `SvmpforgeProductSync/<version> (+site_id)` [P]. |
| Cloudflare WAF / Bot Fight Mode / Super Bot Fight Mode | High | Server-to-server clients send no cookies or JavaScript and get challenged; a challenge on `/wp-json/` returns 403 to a non-browser client [V-credible, S14]. Bot Fight Mode on the Free plan cannot be bypassed per path; WAF skip rules work for custom and managed rules [V-credible, S14]. Cloudflare documents that WordPress loopback requests come from the origin IP and cannot be added as verified bots [V, S15]. | Partial | Skip rule for `/wp-json/svmp/` and `?rest_route=/svmp/`; disable Bot Fight Mode or use Super Bot Fight Mode allow rules; allow-list partner IPs. |
| ModSecurity / OWASP CRS / Imunify360 | Medium | JSON POST bodies containing HTML (descriptions) or URL-like values (image URLs) can trigger CRS false positives and 403 [V, S16 (CRS docs); S17 forum]. | Partial | Read the rule ID from the audit log and remove that rule for `/wp-json/svmp/v1/node/apply` and `/hub/events` only, never disable the whole WAF [V, S16]. |
| HTTP basic auth on staging sites | Medium | Our signed requests do not send basic-auth credentials, so a protected node is unreachable (401). | Not supported in v1 | Exempt `/wp-json/svmp/` from basic auth, or do not pair basic-auth-protected sites. Node returns 401 → SVMP-E2001 or E2006 (ambiguous; troubleshooting explains how to tell). |
| Two-factor / login security plugins | Low | Not involved; we do not log in. | Expected to work | — |

### 3.3 Multilingual and multi-currency

| Extension | Risk | Expected behaviour | v1 support status | Mitigation |
|---|---|---|---|---|
| WPML + WooCommerce Multilingual (WCML) | High | Each translation is a separate product post with its own ID, linked to the original [V-credible, S18 (WPML forum)]. WCML syncs stock between translations [V-credible, S18; sources conflict on which edition is required]. Our hooks would see the original **and** each translation as products. Stock changes WCML copies to translations would look like local edits. | Not supported in v1 (originals only, proposed) | Proposal [P]: on WPML sites, sync **only products in the default language**; skip translations (`_svmp_exclude = all` set automatically) and let WCML propagate locally. Translations are not created on destinations. Needs dedicated design before any claim. |
| Polylang + Polylang for WooCommerce | High | Same model as WPML: separate posts per language, linked [K]. | Not supported in v1 | Same as WPML. |
| TranslatePress, Weglot | Low | Translate strings at render time; no extra product posts [K]. | Expected to work (translations themselves not synced) | Translations are not part of the product data and stay per site. |
| Multi-currency (WCML multi-currency, WooPayments multi-currency, CURCY, WOOCS, Aelia) | Medium | Prices we sync are the store's base-currency prices. Manually set per-currency prices are stored in extension meta and are not synced unless the field mapping includes them. If two stores have **different base currencies**, syncing prices is wrong. | Partial | Field ownership: set prices to "not synced" or "local" when base currencies differ. Connection wizard compares `get_woocommerce_currency()` and warns [P]. |

### 3.4 Product data extensions

| Extension | Risk | Expected behaviour | v1 support status | Mitigation |
|---|---|---|---|---|
| SEO plugins (Yoast SEO, Rank Math, AIOSEO) | Low | SEO meta (titles, descriptions, canonical, schema) lives in plugin meta keys. It is synced only if the sync-eligible field list (to be defined in `woocommerce-product-mapping.md`, not yet written) includes it. Canonical URLs pointing to the source store could cause SEO issues if copied blindly. | Not synced by default [P] | Keep SEO meta per site in v1. |
| Product Add-Ons (WooCommerce Product Add-Ons, YITH, etc.) | Medium | Add-on definitions are extension meta on a simple/variable product. The product syncs; add-on configuration does not. | Partial | Document; consider an extension-meta allow-list later. |
| Product Bundles, Composite Products, Mix and Match | High | Custom product types; component references are local IDs. | Not supported (E3103) | Exclusion rule by product type. |
| WooCommerce Subscriptions (`subscription`, `variable-subscription` types) | High | Custom types; also has its own staging detection that disables automatic renewals when the site URL changes [V, S19]. | Not supported (E3103) | Exclusion rule. |
| WooCommerce Bookings, gift cards, name-your-price | High | Custom types or behaviours. | Not supported (E3103) | Exclusion rule. |
| Custom fields via ACF / meta boxes | Low | Not synced unless included in the field list. | Out of scope | — |

### 3.5 Inventory, ERP, import and bulk tools

| Extension / tool | Risk | Expected behaviour | v1 support status | Mitigation |
|---|---|---|---|---|
| WooCommerce product CSV importer | Low | The importer builds `WC_Product` objects and calls `$object->save()`, then fires `woocommerce_product_import_inserted_product_object` [V-credible, S20 (WC wiki + code mirrors); K: re-verify]. CRUD saves fire our product hooks, so imports are detected (actor `import`). Large imports produce many events; coalescing (§5.3 rule 5) limits them per product per request. | Expected to work | Recommend importing on the **source** store only. |
| Admin quick edit / bulk edit, WooCommerce REST wc/v3, WP-CLI `wp wc product` | Low | Go through CRUD [K]. | Expected to work | — |
| WP All Import (WooCommerce add-on), spreadsheet editors (Smart Manager, WP Sheet Editor) | Medium | May write meta directly instead of calling `save()`, depending on settings [K]. Direct writes are **not detected** (canonical spec §5.4). | Partial | Run nightly reconciliation; prefer modes that use CRUD; run a manual resync after a bulk job. |
| ERP / inventory connectors and plugins that write `_stock` directly (some ERP bridges, ATUM in some modes, custom SQL) | High | Not detected (canonical spec §5.4). Stock drifts until the nightly reconciliation flags it. A connector that writes **absolute** stock on several stores in the network fights with shared-stock deltas. | Partial | Connect the ERP to **one** store only (or the source) through CRUD/REST. Reconciliation catches the rest. |
| Other stock/product sync plugins (e.g. other multi-store sync tools) | High | Two sync systems on the same products create echo loops outside our loop prevention. | Not supported | Do not run another sync plugin on the same products. Doctor detects common ones by plugin slug [P]. |
| Point of sale (WooCommerce POS and similar) | Low | Orders reduce stock through core order stock functions [K]. | Expected to work | — |

### 3.6 Backup, migration and staging tools

| Tool | Risk | Expected behaviour | v1 support status | Mitigation |
|---|---|---|---|---|
| Duplicator, All-in-One WP Migration, UpdraftPlus restore/migrate, WP Staging, host "clone to staging" | High | A clone copies our options, secrets, `site_id` and `_svmp_*` meta. Without protection the clone would push events and heartbeats as the real site, or (for a cloned Hub) dispatch to real nodes. | Protected by clone detection | See [section 7](#7-clonestaging-detection-behaviour). |
| Host search-replace on URL change (live domain move) | Medium | Same detection fires; admin confirms "this site moved". | Supported via confirmation | See section 7. |

## 4. Server and environment features

| Feature | Expected behaviour | Label |
|---|---|---|
| `wp_get_environment_type()` | Values `local`, `development`, `staging`, `production`; defaults to `production`; hosts with staging are asked to set `staging` [V, S21]. Used as an extra signal in clone detection; never the only signal. | [V] |
| `DISABLE_WP_CRON` | Stops cron on page load only; `wp-cron.php` still runs when called directly [V-credible, S22]. | [V] |
| Loopback requests | WP-Cron and Action Scheduler's async runner depend on the site calling itself [K]. Blocked by DNS, load balancers, firewalls or basic auth [V, S23]. | [V] |
| Outbound HTTP (`wp_safe_remote_*`) | Blocks private/loopback IPs by default [K]; our `SVMP_ALLOW_PRIVATE_HOSTS` must hook `http_request_host_is_external` (or equivalent) for lab networks [K]. `WP_HTTP_BLOCK_EXTERNAL` + `WP_ACCESSIBLE_HOSTS` must include the Hub/node hosts [K]. | [K] |

## 5. Hosting limitations

| Limitation | Typical hosts | Impact on sync | Detection | Mitigation |
|---|---|---|---|---|
| **WP-Cron only runs on traffic** | All hosts without real cron | Outbox pushes and heartbeats (60 s) wait for visits; deliveries **to** the Node are unaffected (Hub-driven). The Hub shows "Background runner may be missing", not offline: offline needs 3 min without contact **and** a failed probe (canonical §7; CS-04 resolved). A Hub in this state is unsupported. | Site Health test "Real cron": Action Scheduler past-due `svmp` actions > 5 min [P]. | Real server cron every minute. |
| **Host-managed cron interval** | Kinsta runs server-side `wp-cron.php` every 15 min by default; frequency can be raised via support [V-credible, S24]. WP Engine "Alternate Cron" checks every minute, enabled by support/portal, sets `DISABLE_WP_CRON`, does not work behind custom basic auth [V-credible, S25]. | 15-minute latency on Kinsta defaults. | Same test. | Ask the host for 1-minute cron or Alternate Cron. **Hub on a 15-minute cron is not supported.** |
| **Loopback blocked** | Hosts behind load balancers, strict firewalls, basic auth, Cloudflare | Async Action Scheduler runner and WP-Cron spawn fail. | WordPress Site Health "loopback" test; our doctor repeats it. | Real cron via WP-CLI (does not need loopback). |
| **PHP time limit** (30 s typical on shared hosting) | Shared hosting | Node `apply-batch` stops at its 20 s budget and returns `incomplete: true` (E1008) instead of timing out; a dispatch that dies mid-request is returned to `pending` by the watchdog after 5 min (CS-03 resolved). | Doctor reads `max_execution_time`; attempts log shows E1002 / E1008. | Shared-hosting preset (batch 10); run the Hub runner through WP-CLI (no web time limit). |
| **Memory limit** (128–256 MB) | Shared hosting | Full snapshots of large variable products or media sideloads may exhaust memory → fatal → E5002. | Doctor reads `memory_limit` and `WP_MEMORY_LIMIT`. | ≥ 256 MB on nodes, ≥ 512 MB on the Hub. |
| **Request body limits** (`post_max_size`, Nginx `client_max_body_size`, WAF body limits) | All | Event batches are limited to 20 events and 1 MB and split in half on 413; `apply-batch` to 25 items and 2 MB; a single event over 1 MB after gzip is excluded with E3106 (canonical §6.1, §11, §17.3; CS-06 resolved). | Attempts log shows 413. | Raise limits to ≥ 4 MB so splits are rare. |
| **WAF / bot protection** | Cloudflare, Sucuri, host WAFs, ModSecurity | 403 / challenge pages → E2006 or E1001 with HTML body. | Doctor checks response content type: HTML instead of JSON indicates an intermediary. | Allow-list paths and IPs (section 3.2). |
| **Persistent object cache** | Most managed hosts (Redis/Memcached) | See section 3.1. | Doctor reports `wp_using_ext_object_cache()`. | DB fallback for nonces. |
| **Rate limits** | Managed hosts and WAFs (per-IP request caps) | Many requests from one Hub IP to a node, or many nodes to the Hub, can trigger 429/503. | 429s in attempts; E1004. | Honour `Retry-After` (canonical spec §7); AIMD halves batch and concurrency automatically (E1007 / 429); choose the matching preset (section 5.1) and lower `rpm_limit`; allow-list IPs. |
| **Outbound HTTP blocked or proxied** | Some hosts, `WP_HTTP_BLOCK_EXTERNAL` | Node cannot reach Hub (E1003); Hub cannot reach node; media downloads fail (E4101). | Doctor performs a signed `ping` both ways. | Add hosts to `WP_ACCESSIBLE_HOSTS`; ask host to allow egress. |
| **TLS issues** (expired cert, missing intermediate, old CA bundle) | Any | E1003. | Doctor shows the TLS error text from `WP_Error`. | Fix certificate; update CA bundle. |
| **Media size / type limits** | Any | Files over 10 MB (default) → E4104; types outside jpg/jpeg/png/gif/webp/avif → E4103 (canonical spec §6). AVIF needs server image library support for thumbnails [K]. | Delivery `partial`. | Resize at source; adjust the max size option. |
| **Clock drift** | VPS without NTP | ±300 s skew → E2002 (canonical spec §9). | Doctor compares local UTC with the peer's `Date` header. | Enable NTP / chrony. |
| **Disk / DB size** | Small plans | Events, attempts and logs grow with traffic. | Doctor shows table sizes. | Retention (canonical spec §10), daily `svmp_cleanup`. |
| **SiteGround / other host security layers** | SiteGround and others | Host security plugins may block REST or change cron; no official SiteGround source was found for this combination [K]. | Doctor tests. | Treat as generic WAF/cron issues. |

### 5.1 Hosting profiles and performance presets

Each destination lane starts from a **preset** (canonical §18.4) and then adapts with AIMD (increase after 5 healthy batches; halve on 429/503/timeout, p95 > 10 s or memory load > 85%). The preset is chosen per site in Connected websites → site → Performance; Custom allows explicit values. Expected behaviour is a design expectation **to be measured** (PT-01…PT-08 on R1); nothing here is a test result.

| Profile | Preset (batch / concurrency / RPM) | Runner requirement — Hub | Runner requirement — Node | Expected behaviour [P] |
|---|---|---|---|---|
| **Shared hosting** (cPanel-style, PHP workers shared, 30 s / 128–256 MB limits, loopback often blocked) | **10 / 1 / 30** | Not recommended. Allowed only for ≤ 3 stores and ≤ 5k products, with a per-minute cron line running `wp svmp worker --max-runtime=55` (or the host's cron calling it through WP-CLI) | Cron loop mode if the host offers cron; otherwise none (best effort) | Fields only: roughly 1–3 items/s per destination, so a 100k initial sync takes many hours (estimate 9–28 h); realtime without a source runner is best effort (no PT-01 target). Bulk is the first thing AIMD throttles when the store gets traffic. |
| **Managed WordPress** (WP Engine, Kinsta and similar: platform cron, WP-CLI, no daemons) | **25 / 2 / 120** | Platform cron every minute running `wp svmp worker --max-runtime=55`, with `DISABLE_WP_CRON`. A 15-minute platform cron is **not supported** for a Hub; ask the host for 1-minute cron / Alternate Cron | Same cron loop mode (recommended) | PT-01 achievable with runners on source and Hub; bulk shares at most `C-1` slots, so live updates stay responsive (PT-05). |
| **VPS / dedicated** (own server, PHP-FPM tuned, systemd) | **50 / 4 / 300** | Daemon: systemd unit running `wp svmp worker --max-runtime=300 --memory-limit=256M`, `Restart=always`; plus a 5-minute cron safety net that exits if the daemon heartbeat is fresh | Daemon or cron loop mode | Reference for PT-02 (≥ 12 simple products/s on R1) once measured; media may use 2 slots. |
| **Custom** | admin-set (batch 5–max, concurrency 1–max) | as above | as above | AIMD still applies within the maxima. |

Common rules for every profile:

- A plain per-minute `wp action-scheduler run` cannot meet PT-01 (canonical §18.1); use `wp svmp worker`.
- An `initial_sync` job with more than 1,000 eligible products refuses to start if no server runner has checked in on the Hub in the last 10 minutes (background-processing doc §3.3).
- Without any Hub runner: banner "Background runner not running", Site Health critical, running jobs `stalled` after 3 min, realtime drained only opportunistically by Action Scheduler with the shared-hosting preset.
- Maintenance / quiet windows per destination pause bulk work and keep realtime.
- Per-destination token bucket (`rpm_limit`) and global Hub outbound concurrency (default 8) cap load regardless of AIMD.

## 6. Known limitations (v1)

1. Changes written directly to the database or to meta without WooCommerce CRUD are **not detected**. Nightly reconciliation finds the drift (canonical spec §5.4, §7).
2. Real-time sync depends on cron. Without real server cron, latency depends on traffic and loopbacks (canonical spec §2).
3. The Hub is a single coordinator. If it is down, nodes keep their outbox and changes resume when it returns; nothing is exchanged between nodes meanwhile.
4. Extension product types (bundles, composites, subscriptions, bookings …) are not synced (E3103).
5. Multilingual sites (WPML, Polylang) are not supported beyond the proposed "default language only" mode, which is itself not yet designed in detail.
6. Stores with different base currencies must not sync prices.
7. Network activation on Multisite is not supported.
8. The block-based product editor is not supported (it is removed in WC 11.0; on 10.8–10.9 our product-screen UI is missing when it is enabled).
9. Brands sync only where the destination has WooCommerce Brands enabled (otherwise skipped with a warning).
10. Sites behind HTTP basic auth cannot be paired.
11. Order synchronisation is out of scope (D-27).
12. Not tested on any host, plugin or theme yet. Every row in this document is an expectation.
13. Scale: documented envelope about 2–25 stores and about 50k products per store; the 100k+ design target is claimed only after PT-02…PT-06 pass on R1 (canonical §2, §20).
14. A Hub without a server-side runner is not supported; jobs over 1,000 products refuse to start without one.

## 7. Clone/staging detection behaviour [P]

**Problem.** A copy of a paired site (staging clone, backup restore on a new domain, local copy) carries the real site's `svmp_site_id`, encrypted secret and `_svmp_*` meta. If nothing stops it, a node clone sends events and heartbeats **as the real site**, and a Hub clone dispatches to **real production nodes** with valid secrets.

**Fingerprint.** At pairing (and after every confirmed move) each site stores the option `svmp_site_fingerprint`:

```
sha256( normalized home_url() | normalized site_url() | DB_NAME | $wpdb->prefix | get_current_blog_id() )
```

Normalisation: lower-case host, strip trailing slash, keep scheme and path. The Hub also stores each node's registered `home_url` in `svmp_sites`.

**When it is checked.**
- On every admin page load (cheap comparison, result cached for one request).
- Before every outbox push, heartbeat and Hub dispatch run.
- On every inbound signed request (the receiving site checks its own fingerprint).
- On the Hub: every heartbeat carries the node's current `home_url` and fingerprint; a mismatch with the registry is rejected.
- `wp_get_environment_type()` returning `staging`, `development` or `local` while the stored fingerprint was taken in `production` is treated as a mismatch even if the URL is unchanged.

**What happens on mismatch (node).**
1. The node enters **Identity check required**. Outbox push, heartbeat and digest stop. Local changes are still recorded in the outbox (so a genuine move loses nothing), but nothing is sent.
2. The `apply` endpoint refuses with HTTP 409 and **SVMP-E2008 site identity mismatch** (canonical §9.5, §11). On the Hub, E2008 holds the site's whole lane (canonical §7).
3. A non-dismissible admin notice (capability `svmp_manage_connections`) and a Site Health **critical** result explain the situation.
4. The admin chooses one of:
   - **"This site moved to a new address."** Sends a signed `identity_update` to the Hub with the old and new URLs. The Hub admin must approve the new URL (two-sided confirmation, because the clone could also claim this). On approval both sides store the new fingerprint and sync resumes.
   - **"This is a copy (staging/test)."** Deletes the local secret, `svmp_site_id` and pending outbox on this copy. Product `_svmp_*` meta is kept but marked inactive. The copy can later be paired as a **new** site, in which case initial linking runs again and the old `_svmp_gpid` values are re-validated by the Hub before use.
   - There is no "ignore" option.

**What happens on mismatch (Hub).** A cloned Hub is the more dangerous case. On mismatch the Hub pauses **all** lanes (status `paused`), stops dispatch and reconciliation, and refuses node events with E2008. The same two choices apply. Choosing "This is a copy" on a Hub deletes all node secrets on the copy.

**Hub-side duplicate detection.** If the Hub receives heartbeats for the same `site_id` from two different `home_url`s, it keeps the registered one, rejects the other with E2008 and raises an alert.

**Test status:** Not yet tested.

## 8. Test matrix to run before release

Full cartesian coverage is not practical. We use the fixed combinations below plus a pairwise set generated over the dimensions in 8.2. All results are recorded in a test report per release (pass / fail / issue ID). Status of every row today: **Not yet tested**.

### 8.1 Mandatory combinations

| ID | Role setup | PHP | WordPress | WooCommerce (Action Scheduler) | HPOS | Object cache | Cron | Purpose |
|---|---|---|---|---|---|---|---|---|
| T-01 | Dedicated Hub + 2 nodes | 8.3 | 7.0.x | latest 11.x (AS 4.x) | On | None | Real cron (WP-CLI) | Baseline, recommended setup |
| T-02 | Dedicated Hub + 2 nodes | 8.1 | 6.9.x | 10.8 (AS 3.9.x [K]) | Off (legacy) | None | Real cron | Oldest supported stack |
| T-03 | Dedicated Hub + 3 nodes | 8.4 | 7.0.x | latest 11.x | On | Redis | Real cron | Newest PHP, object cache |
| T-04 | Combined Hub+Node + 2 nodes | 8.3 | 7.0.x | 11.0 | Compatibility mode | Redis | Hub real cron; nodes WP-Cron only | Combined role; traffic-driven nodes |
| T-05 | Dedicated Hub + 2 nodes, one node in a Multisite sub-site | 8.3 | 7.0.x | latest 11.x | On | None | Real cron | Multisite per-site activation |
| T-06 | Hub + 2 nodes, mixed node versions (one N, one N-1 plugin) | 8.3 | 7.0.x / 6.9.x | 11.x / 11.1 | Mixed | Mixed | Real cron | Version window (deployment doc) |
| T-07 | Hub + 2 nodes, one node behind Cloudflare WAF (skip rule) and one with Wordfence | 8.3 | 7.0.x | latest 11.x | On | None | Real cron | WAF guidance |
| T-08 | Hub + node; clone the node and the Hub to staging URLs | 8.3 | 7.0.x | latest 11.x | On | None | Real cron | Clone detection (section 7) |
| T-09 | Hub + 2 nodes with the WC 10.x product editor beta enabled on one node | 8.1 | 6.9.x | 10.8 | On | None | Real cron | Beta editor saves detected |
| T-10 | Hub + 5 nodes, 5 000 products, 20 000 variations | 8.3 | 7.0.x | latest 11.x | On | Redis | Real cron | Load and reconciliation (targets from D-09) |
| T-11 | Hub + 2 nodes on shared hosting limits (128 MB, 30 s, loopback blocked) | 8.1 | 7.0.x | latest 11.x | On | None | WP-Cron | Degraded-host behaviour and diagnostics |
| T-12 | Hub + 2 nodes, WPML+WCML on one node | 8.3 | 7.0.x | latest 11.x | On | None | Real cron | Confirms "translations skipped" behaviour |
| T-13 | R1: Hub 4 vCPU/8 GB + 1 destination 2 vCPU/4 GB, 100k simple and 100k variable products | 8.3 / 8.2 | 7.0.x | latest 11.x | On | Redis on Hub | `wp svmp worker` daemon on Hub, cron loop on Nodes | PT-01…PT-08 (canonical §20) |
| T-14 | Hub (VPS preset) + one destination on each preset: shared, managed, VPS | 8.3 | 7.0.x | latest 11.x | On | Mixed | Per profile (section 5.1) | Preset starting values, AIMD behaviour, storefront impact (PT-03) |
| T-15 | Hub + 2 nodes, runner killed mid-job, destination 503 / timeout injection | 8.3 | 7.0.x | latest 11.x | On | None | Cron loop | Stalled detection and recovery (PT-06, PT-07) |

### 8.2 Pairwise dimensions

PHP {8.1, 8.2, 8.3, 8.4} × WordPress {6.9.x, 7.0.x} × WooCommerce {10.8, 11.0, latest} × HPOS {on, off, compatibility} × object cache {none, Redis, Memcached} × runner {none (WP-Cron/async), system cron → wp-cron.php, `wp svmp worker` cron loop, `wp svmp worker` daemon} × DB {MySQL 8.0, MariaDB 10.6, MariaDB 10.11} × role {dedicated Hub, combined}. Invalid pairs (WC ≥ 11.2 with WP 6.9) are removed.

### 8.3 Scenario suite run on every combination

Pairing and rotation; product create/update/trash/restore/delete; variation changes; shared-stock concurrent sales on two nodes; `stock.set` conflict; media add/replace/fail; term create/rename; exclusions; node offline 1 h and recovery; Hub offline and recovery; circuit breaker; manual retry; nightly reconciliation with injected drift; plugin upgrade with pending queues; uninstall.

### 8.4 Third-party smoke list

Each release runs a smoke subset with: WP Rocket, LiteSpeed Cache, Redis Object Cache, Wordfence, Cloudflare (free plan with skip rule), WPML+WCML, Yoast SEO, WP All Import, WooCommerce CSV importer, WooCommerce Subscriptions (expect E3103/exclusion), Product Bundles (expect E3103/exclusion).

## 9. How compatibility will be verified

1. **Source check (Phase 3).** Re-verify every [K] item against the WooCommerce/WordPress source code and code reference once direct access is available; change the label to [V] or correct the row.
2. **Automated tests in CI.** PHPUnit integration tests (WordPress test suite + WooCommerce) on the pairwise matrix; at least T-01, T-02 and T-03 on every pull request; the full pairwise set nightly.
3. **Multi-site end-to-end tests.** Containerised Hub + nodes (e.g. `wp-env` or Docker Compose) running the scenario suite (8.3). Network faults injected with a proxy (latency, 5xx, 429, drops, clock skew).
4. **Manual test passes** for third-party plugins (8.4) and hosts (at least one managed host with WP-Cron replacement and one shared host) before each minor release.
5. **WooCommerce QIT** validation tests where available (header checks, activation, PHP compatibility) [V-credible, S26].
6. **Results are published** in this document: the "Test status" column changes from "Not yet tested" to "Tested on <version>, <date>, <result>" only with a linked test report. No row is marked as working without one.
7. **Re-check at each WooCommerce/WordPress release.** Update `WC tested up to` / `Tested up to` only after T-01, T-03 and the scenario suite pass on the new version.

**Current state (Phase 4, 2026-10-16).** CI runs on every push:
- unit tests on PHP 8.1–8.4;
- integration tests on the two supported boundary pairs, **WordPress 6.9 + WooCommerce 10.8.0** (declared minimums) and **WordPress 7.1 + the latest WooCommerce** (11.2.1 at the time of writing);
- a two-site end-to-end test (`dev/e2e/two-sites.sh`: Hub and store on separate WordPress installs over HTTP, plain permalinks).

These cover foundation features only (pairing, signing, rotation, disconnect, schema, audit). The T-rows above stay "Not yet tested" until product sync exists. Setting up the 6.9 pair confirmed that **WooCommerce 11.2 refuses to activate on WordPress 6.9**, which matches the requirement noted in §1.

## 10. Issues found in canonical spec

> **Resolved in canonical spec v1.2 — see [`spec-review-resolutions.md`](../architecture/spec-review-resolutions.md).** Kept as the record of the v1.0 review (prefix CS-). The Status column names the governing canonical section; where the "Proposed fix" differs, the spec wins.

| ID | Spec section | Problem | Proposed fix | Status |
|---|---|---|---|---|
| CS-01 | §3 (WordPress row) | Says we follow WooCommerce's minimum at release time ("L-2" policy). WooCommerce moved from L-2 to **L-1** with WC 7.8 (June 2023): latest WordPress and the previous version [V, S4]. | Replace "L-2" with "L-1 (WooCommerce's WordPress support policy)". Keep 6.9 as minimum (it is the previous major branch). | Resolved: L-1, WC minimum 10.8 (§3) |
| CS-02 | §5.4, term events | Core Brands (`product_brand`, WC 9.6+) is present on every supported WooCommerce version [V, S10] but is not in the term hook list, so brands would not sync. | Add `product_brand` to the `created_term` / `edited_term` taxonomies and to the term map. | Resolved: `product_brand` added (§5.4) |
| CS-03 | §6.1, §6 step 3 | No lease/timeout for `processing`. If PHP dies mid-dispatch (time limit, fatal), the delivery stays `processing` and, because of per-product ordering, blocks every later version of that GPID in that lane forever. | Add a processing lease (proposed 5 min, or Action Scheduler's timeout period). An expired lease returns the delivery to `retry_scheduled` and records an attempt with E1002. Safe because apply is idempotent (inbox). | Resolved: reaper/watchdog returns `processing` > 5 min to `pending` (§6.4, §18.2) |
| CS-04 | §7 heartbeat | Heartbeat runs every 60 s as an Action Scheduler action, but real cron is only *recommended* on nodes. A low-traffic node without real cron misses heartbeats and is marked `offline`; if `offline` holds its lane, deliveries stall even though the node's REST endpoint (which needs no cron) is reachable. | Only the circuit breaker (failed calls) should hold a lane. "Missed heartbeat" should mark the node *stale* (warning) and let the Hub try a probe before holding. | Resolved: any signed request is a heartbeat; offline needs a failed probe; only the circuit breaker holds a lane (§7) |
| CS-05 | §9 request signing | Only requests are signed. Responses (notably `GET /node/digest`) are not authenticated, so a page cache/CDN could serve a stale digest for a different request without detection. | Sign responses: `X-Svmp-Signature` over status + request nonce + sha256(body). Send `Cache-Control: no-store` on every `svmp/v1` response. | Resolved: signed responses, `Cache-Control: no-store` (§9.2) |
| CS-06 | §6 step 1, §7 | Batches are limited by count (20 events) only; 413 is permanent. A batch of large variable-product snapshots can exceed host body limits and then every retry of the same batch fails permanently. | Also limit batches by bytes (proposed 2 MB, configurable); on 413, split the batch and resend before treating any single event as permanent. | Resolved: 20 events and 1 MB, split on 413 (§6.1); apply-batch 2 MB (§17.3); E3106 for oversized events (§11) |
| CS-07 | §11 error codes | No code for clone/staging identity mismatch (section 7). | Add **SVMP-E2008 site identity mismatch (possible clone or moved site)**, permanent, needs admin confirmation. | Resolved: E2008 (§9.5, §11) |
| CS-08 | §7 retries, §10 inbox retention | Backoff is listed for 8 attempts but attempts are configurable to 15; delays for attempts 9–15 are undefined. Separately, a delivery can wait in `needs_admin` longer than the 30-day inbox retention; a **manual retry** after the inbox row is purged would re-apply a `stock.adjusted` delta that may already have been applied (ack lost), causing double counting. | Cap delay at 128 min for attempts 9–15 (worst case ≈ 19 h). Inbox retention counts from the **last** attempt for that `event_id`, or the Hub refuses manual retry of `stock.adjusted` deliveries older than inbox retention and offers "reconcile stock" instead. | Resolved: 128-min cap; inbox ≥ 30 days not lowerable; E3401 blocks stale-delta replay (§7, §10) |
| CS-09 | §7 digest, §4 identity | Digest returns `gpid, version, _svmp_hash, stock` only. Rebuilding a lost Hub's identity map (disaster recovery) needs local ID, kind, role, source site and source ID too. Pairing also always assigns a **new** `site_id`, while node meta `_svmp_source_site` refers to the old ones. | Add a `full=1` digest variant returning `local_id, kind, _svmp_role, _svmp_source_site, _svmp_source_id`. Add a "re-adopt" pairing mode in which the Hub accepts the node's existing `svmp_site_id` (Hub admin confirms). | Resolved: re-adopt pairing mode plus full digest (§9.1, §7) |
| CS-10 | §1 / §12 | Notifications (email/admin alerts) are not specified, though the UI concept lists a Notifications center (S19, Round 2). | Add a notifications section (events, recipients, throttling). Proposal in `docs/operations/installation-and-configuration.md` §8. | Resolved: notifications §13 |
| CS-11 | §9 secrets at rest | Falling back to `AUTH_KEY` + `SECURE_AUTH_SALT` means any salt rotation (security plugins offer one-click salt regeneration) silently makes all stored secrets undecryptable, which surfaces as bad signatures. | Keep the fallback but store a key check value (e.g. encrypted known string) so the plugin can detect "key changed" and report a dedicated error instead of E2001; make `SVMP_ENCRYPTION_KEY` mandatory on the Hub. | Resolved: key check value, E2009, key required on the Hub (§9.4) |
| CS-12 | §3 compatibility | Our PHP minimum (8.1) is stricter than WooCommerce 10.5–11.5 (PHP 7.4). Not wrong, but the spec does not state that installation must fail gracefully. | State that activation on PHP < 8.1 is refused by the `Requires PHP` header and a runtime guard with a clear admin notice. | Resolved: activation refused with a notice (§3) |

## Sources

Search extracts only (direct page access blocked). Re-verify when access is available.

| ID | URL | Used for |
|---|---|---|
| S1 | https://developer.woocommerce.com/?p=8771554 ("New Requirement for WooCommerce 11.6: PHP 8.1+"); https://developer.woocommerce.com/2026/09/08/from-php-7-4-to-8-1/ | PHP 8.1 in WC 11.6 (Feb 2027), 11.3 notice, PHP 8.3 recommendation |
| S2 | https://wordpress.org/plugins/woocommerce/ ; https://github.com/woocommerce/woocommerce-back-in-stock-notifications-migrator/pull/21 ; https://ovirium.com/blog/woocommerce-minimum-wordpress-php-versions/ | WC 11.2.1 current, requires WP 7.0; WC 11.0 requires WP 6.9 |
| S3 | https://woocommerce.com/document/update-php-wordpress/ | WC 10.5–10.8 minimum WP/PHP table |
| S4 | https://developer.woocommerce.com/2023/02/23/revisiting-wordpress-core-support-policy-for-woocommerce/ ; https://woocommerce.com/support-policy/ ; https://developer.woocommerce.com/2020/05/08/wordpress-core-support-policy/ | L-2 (2020) replaced by L-1 from WC 7.8 |
| S5 | https://wordpress.org/download/releases/ (via ml.wordpress.org mirror); https://fyrepress.com/blog/wordpress-7-0-php-requirements-explained | WP 7.0 released; PHP 7.4 minimum |
| S6 | https://developer.woocommerce.com/2026/06/17/changes-to-action-scheduler/ ; https://developer.woocommerce.com/2026/08/04/woocommerce-11-0/ ; https://github.com/Automattic/woocommerce-payments/pull/12138 | Action Scheduler 4.0.0 with WC 11.0; 4.1.0/4.2.0 exist |
| S7 | https://wordpress.org/plugins/action-scheduler/ ; https://wp-kama.com/plugin/woocommerce/hook/action_scheduler_enable_failed_action_cleanup | Failed-action purge after 3 months, daily cleanup at 3 am, opt-out filter |
| S8 | https://woocommerce.com/document/high-performance-order-storage/ ; https://developer.woocommerce.com/docs/features/high-performance-order-storage/enable-hpos/ | HPOS default since 8.2, compatibility mode |
| S9 | https://developer.woocommerce.com/2026/06/02/product-editor-beta-retiring/ ; https://developer.woocommerce.com/2026/07/13/woocommerce-11-0-pre-release/ | Product editor beta removed in 11.0 |
| S10 | https://developer.woocommerce.com/2025/01/17/enabling-brands-update-for-woocommerce-9-6 | Brands core in 9.6, `product_brand` |
| S11 | https://adtribes.io/woocommerce-product-identifiers/ ; https://wpsheeteditor.com/woocommerce-add-isbn-upd-ean-quickly-spreadsheet | GTIN field in 9.2, `_global_unique_id`, uniqueness (credible third-party; re-verify) |
| S12 | https://pressable.com/knowledgebase/understand-and-use-transients-in-wordpress/ | Transients in persistent object cache can vanish |
| S13 | https://seahawkmedia.com/?p=382915 ; https://lists.wordpress.org/pipermail/wp-trac/2019-May/389172.html | Security plugins / host config blocking loopback and outgoing requests |
| S14 | https://docs.wcpos.com/support/troubleshooting/cloudflare ; https://stackharbor.com/en/knowledge-base/cffix-rest-api-blocked-security-settings/ | Cloudflare challenges on `/wp-json/`, Bot Fight Mode, skip rules |
| S15 | https://developers.cloudflare.com/bots/reference/wordpress-loopback-issue | Cloudflare WordPress loopback issue |
| S16 | https://coreruleset.org/docs/2-how-crs-works/2-3-false-positives-and-tuning/ | CRS false positives and targeted tuning |
| S17 | https://community.bunkerweb.io/t/modsecurity-crs-4-19-0-blocking-json-post-with-930120-932235-949110-lfi-rce-false-positives/78 | JSON POST false positives (forum) |
| S18 | https://wpml.org/forums/topic/multilingual-cms-stock ; https://wpml.org/forums/topic/stock-quantities-not-syncing-properly-across-translations-causing-incorrect-out-of-stock-beh/ | WPML separate IDs per translation; WCML stock sync (forum-level) |
| S19 | https://woocommerce.com/document/subscriptions-handles-staging-sites/ | Subscriptions staging detection via stored site URL |
| S20 | https://github.com/woocommerce/woocommerce/wiki/Product-CSV-Importer-&-Exporter ; https://wp-kama.com/plugin/woocommerce/hook/woocommerce_product_import_inserted_product_object | CSV importer saves via product objects |
| S21 | https://developer.wordpress.org/reference/functions/wp_get_environment_type/ ; https://make.wordpress.org/core/2020/07/24/new-wp_get_environment_type-function-in-wordpress-5-5/ | Environment types |
| S22 | https://kinsta.com/knowledgebase/disable-wp-cron/ | `DISABLE_WP_CRON` semantics |
| S23 | https://lists.wordpress.org/pipermail/wp-trac/2019-May/389172.html | Loopback failure causes |
| S24 | https://kinsta.com/blog/disable-wp-cron/ | Kinsta 15-minute server cron |
| S25 | https://wpengine.com/blog/wordpress-cron-job-guide/ ; https://wordpress.org/support/?p=16360231 | WP Engine Alternate Cron |
| S26 | https://developer.woocommerce.com/docs/extensions/core-concepts/example-header-plugin-comment/ ; https://qit.woo.com/docs/managed-tests/validation/ | `WC requires at least` / `WC tested up to` headers, QIT validation |
